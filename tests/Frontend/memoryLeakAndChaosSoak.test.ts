import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, shallowRef, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { tableLinkBus } from '../../resources/js/composables/useTableLinkBus'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import type { TabulaEchoChannel, TabulaEchoClient } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { BatchComponentInteractionResponse, TableRefreshPayload } from '../../resources/js/types/wire'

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
            on: vi.fn(() => () => {}),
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

interface ListenerRegistry {
    add: (type: string, listener: EventListenerOrEventListenerObject, options?: boolean | AddEventListenerOptions) => void
    remove: (type: string, listener: EventListenerOrEventListenerObject, options?: boolean | EventListenerOptions) => void
    count: () => number
}

function createListenerRegistry(): ListenerRegistry {
    const buckets = new Map<string, Set<EventListenerOrEventListenerObject>>()

    function bucketKey(type: string, options?: boolean | AddEventListenerOptions | EventListenerOptions): string {
        const capture = typeof options === 'boolean' ? options : Boolean(options?.capture)
        return `${type}:${capture ? '1' : '0'}`
    }

    return {
        add(type, listener, options) {
            const key = bucketKey(type, options)
            let set = buckets.get(key)
            if (!set) {
                set = new Set()
                buckets.set(key, set)
            }
            set.add(listener)
        },
        remove(type, listener, options) {
            const key = bucketKey(type, options)
            const set = buckets.get(key)
            if (!set) {
                return
            }
            set.delete(listener)
            if (set.size === 0) {
                buckets.delete(key)
            }
        },
        count() {
            let total = 0
            for (const set of buckets.values()) {
                total += set.size
            }
            return total
        },
    }
}

describe('Frontend Memory-Leak, Chaos, Race-Condition, IME & Smart-Polling Soak', () => {
    const mountedWrappers: VueWrapper[] = []
    const activeScopes: EffectScope[] = []

    function trackWrapper(wrapper: VueWrapper): VueWrapper {
        mountedWrappers.push(wrapper)
        return wrapper
    }

    function trackScope(scope: EffectScope): EffectScope {
        activeScopes.push(scope)
        return scope
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
        tableLinkBus.reset()
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: true,
        })
    })

    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        tableLinkBus.reset()
        vi.useRealTimers()
        vi.unstubAllGlobals()
        vi.restoreAllMocks()
        document.body.innerHTML = ''
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: true,
        })
        if ('Echo' in window) {
            delete (window as { Echo?: unknown }).Echo
        }
    })

    it(
        'completes a 50-cycle SPA mount/unmount soak with zero leaked listeners, timers, or observers',
        { timeout: 20_000 },
        async () => {
        vi.useFakeTimers()

        const docListeners = createListenerRegistry()
        const winListeners = createListenerRegistry()

        const origDocAdd = document.addEventListener.bind(document)
        const origDocRemove = document.removeEventListener.bind(document)
        vi.spyOn(document, 'addEventListener').mockImplementation((type, listener, options) => {
            if (listener) {
                docListeners.add(type, listener, options)
            }
            origDocAdd(type, listener as EventListenerOrEventListenerObject, options)
        })
        vi.spyOn(document, 'removeEventListener').mockImplementation((type, listener, options) => {
            if (listener) {
                docListeners.remove(type, listener, options)
            }
            origDocRemove(type, listener as EventListenerOrEventListenerObject, options)
        })

        const origWinAdd = window.addEventListener.bind(window)
        const origWinRemove = window.removeEventListener.bind(window)
        vi.spyOn(window, 'addEventListener').mockImplementation((type, listener, options) => {
            if (listener) {
                winListeners.add(type, listener, options)
            }
            origWinAdd(type, listener as EventListenerOrEventListenerObject, options)
        })
        vi.spyOn(window, 'removeEventListener').mockImplementation((type, listener, options) => {
            if (listener) {
                winListeners.remove(type, listener, options)
            }
            origWinRemove(type, listener as EventListenerOrEventListenerObject, options)
        })

        interface TrackedResizeObserver {
            observed: Set<Element>
            disconnected: boolean
            trigger: () => void
        }
        const resizeObservers: TrackedResizeObserver[] = []

        class MockResizeObserver {
            private readonly callback: ResizeObserverCallback
            readonly state: TrackedResizeObserver

            constructor(callback: ResizeObserverCallback) {
                this.callback = callback
                this.state = {
                    observed: new Set(),
                    disconnected: false,
                    trigger: () => {
                        if (!this.state.disconnected && this.state.observed.size > 0) {
                            const target = Array.from(this.state.observed)[0]!
                            this.callback(
                                [
                                    {
                                        target,
                                        contentRect: target.getBoundingClientRect(),
                                        borderBoxSize: [],
                                        contentBoxSize: [],
                                        devicePixelContentBoxSize: [],
                                    } as unknown as ResizeObserverEntry,
                                ],
                                this as unknown as ResizeObserver,
                            )
                        }
                    },
                }
                resizeObservers.push(this.state)
            }

            observe(target: Element): void {
                this.state.disconnected = false
                this.state.observed.add(target)
            }

            unobserve(target: Element): void {
                this.state.observed.delete(target)
            }

            disconnect(): void {
                this.state.observed.clear()
                this.state.disconnected = true
            }
        }

        interface TrackedIntersectionObserver {
            observed: Set<Element>
            disconnected: boolean
            trigger: (isIntersecting: boolean) => void
        }
        const intersectionObservers: TrackedIntersectionObserver[] = []

        class MockIntersectionObserver {
            private readonly callback: IntersectionObserverCallback
            readonly root = null
            readonly rootMargin = '0px'
            readonly thresholds = [0]
            readonly state: TrackedIntersectionObserver

            constructor(callback: IntersectionObserverCallback) {
                this.callback = callback
                this.state = {
                    observed: new Set(),
                    disconnected: false,
                    trigger: (isIntersecting: boolean) => {
                        if (!this.state.disconnected && this.state.observed.size > 0) {
                            const target = Array.from(this.state.observed)[0]!
                            this.callback(
                                [
                                    {
                                        target,
                                        isIntersecting,
                                        intersectionRatio: isIntersecting ? 1 : 0,
                                        boundingClientRect: target.getBoundingClientRect(),
                                        intersectionRect: target.getBoundingClientRect(),
                                        rootBounds: null,
                                        time: Date.now(),
                                    } as IntersectionObserverEntry,
                                ],
                                this as unknown as IntersectionObserver,
                            )
                        }
                    },
                }
                intersectionObservers.push(this.state)
            }

            observe(target: Element): void {
                this.state.disconnected = false
                this.state.observed.add(target)
            }

            unobserve(target: Element): void {
                this.state.observed.delete(target)
            }

            disconnect(): void {
                this.state.observed.clear()
                this.state.disconnected = true
            }

            takeRecords(): IntersectionObserverEntry[] {
                return []
            }
        }

        vi.stubGlobal('ResizeObserver', MockResizeObserver)
        vi.stubGlobal('IntersectionObserver', MockIntersectionObserver)

        const activeIntervals = new Set<unknown>()
        const activeTimeouts = new Map<unknown, string | undefined>()
        const origSetInterval = globalThis.setInterval
        const origClearInterval = globalThis.clearInterval
        const origSetTimeout = globalThis.setTimeout
        const origClearTimeout = globalThis.clearTimeout

        vi.spyOn(globalThis, 'setInterval').mockImplementation(((
            fn: TimerHandler,
            ms?: number,
            ...args: unknown[]
        ) => {
            const id: unknown = origSetInterval(fn, ms, ...args)
            activeIntervals.add(id)
            return id
        }) as unknown as typeof setInterval)

        vi.spyOn(globalThis, 'clearInterval').mockImplementation(((id?: unknown) => {
            if (id !== undefined) {
                activeIntervals.delete(id)
            }
            origClearInterval(id as ReturnType<typeof setInterval>)
        }) as unknown as typeof clearInterval)

        vi.spyOn(globalThis, 'setTimeout').mockImplementation(((
            fn: TimerHandler,
            ms?: number,
            ...args: unknown[]
        ) => {
            let id: unknown
            const wrapped: TimerHandler =
                typeof fn === 'function'
                    ? (...cbArgs: unknown[]) => {
                          activeTimeouts.delete(id)
                          ;(fn as (...inner: unknown[]) => void)(...cbArgs)
                      }
                    : fn
            id = origSetTimeout(wrapped, ms, ...args)
            activeTimeouts.set(id, new Error(`timeout(${String(ms)})`).stack)
            return id
        }) as unknown as typeof setTimeout)

        vi.spyOn(globalThis, 'clearTimeout').mockImplementation(((id?: unknown) => {
            if (id !== undefined) {
                activeTimeouts.delete(id)
            }
            origClearTimeout(id as ReturnType<typeof setTimeout>)
        }) as unknown as typeof clearTimeout)

        const basePayload = createTablePayload({
            schema: {
                name: 'soak_orders',
                pagination_mode: 'load_more',
                auto_load_on_scroll: true,
                poll_interval_ms: 5000,
                poll_include: [],
                capabilities: {
                    column_visibility: true,
                    context_menu: true,
                    exports: true,
                    row_expanding: true,
                },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
                row_actions: [
                    {
                        key: 'inspect',
                        label: 'Inspect',
                        icon: null,
                        type: 'function',
                        variant: 'secondary',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: null,
                    },
                ],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true, toggleable: true }),
                createColumnSchema({ key: 'name', label: 'Customer', toggleable: true }),
            ],
            rows: [
                createTableRow({ _key: 'r1', cells: { id: 1, name: 'Row 1' } }),
                createTableRow({ _key: 'r2', cells: { id: 2, name: 'Row 2' } }),
            ],
            meta: {
                mode: 'load_more',
                per_page: 2,
                total: 10,
                next_cursor: 'cursor_2',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
        })

        const runCycle = async (cycle: number): Promise<void> => {
            const transport = createMockTransport({
                getHandler: (call) => ({
                    ...basePayload,
                    schema: null,
                    data: [
                        createTableRow({ _key: `r3_${cycle}`, cells: { id: 3, name: `Loaded ${cycle}` } }),
                    ],
                    meta: {
                        mode: 'load_more',
                        per_page: 2,
                        total: 10,
                        next_cursor: null,
                        prev_cursor: 'cursor_1',
                        has_more: false,
                        has_previous: true,
                    },
                    state: call.state,
                }),
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: basePayload,
                    transport,
                    options: { syncUrl: false },
                },
                attachTo: document.body,
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Exercise column customizer popover listeners
            await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(wrapper.find('[data-tabula-column-customizer]').exists()).toBe(true)

            // Exercise row context menu listeners
            await wrapper.find('[data-tabula-row="r1"]').trigger('contextmenu', { clientX: 24, clientY: 36 })
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(wrapper.find('[data-tabula-context-menu]').exists()).toBe(true)

            // Exercise export modal focus trap & overlay listeners
            await wrapper.find('[data-tabula-export-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(true)

            // Exercise ResizeObserver & IntersectionObserver (triggers loadMore + flashTimer)
            for (const obs of resizeObservers) {
                if (!obs.disconnected) {
                    obs.trigger()
                }
            }
            for (const obs of intersectionObservers) {
                if (!obs.disconnected) {
                    obs.trigger(true)
                }
            }
            await flushPromises()

            wrapper.unmount()
            await flushPromises()
        }

        // Warm up Vue's one-time renderer devtools hook timer before measuring the 50-cycle soak baseline.
        await runCycle(-1)
        vi.advanceTimersByTime(3500)
        await flushPromises()
        resizeObservers.length = 0
        intersectionObservers.length = 0

        const baselineDocListeners = docListeners.count()
        const baselineWinListeners = winListeners.count()
        const baselineTimers = vi.getTimerCount()
        expect(baselineDocListeners).toBe(0)
        expect(baselineWinListeners).toBe(0)
        expect(baselineTimers).toBe(0)
        expect(activeIntervals.size).toBe(0)
        expect(activeTimeouts.size).toBe(0)

        for (let cycle = 0; cycle < 50; cycle++) {
            await runCycle(cycle)
        }

        expect(docListeners.count()).toBe(baselineDocListeners)
        expect(winListeners.count()).toBe(baselineWinListeners)
        expect(resizeObservers.length).toBeGreaterThanOrEqual(50)
        expect(resizeObservers.every((obs) => obs.disconnected && obs.observed.size === 0)).toBe(true)
        expect(intersectionObservers.length).toBeGreaterThanOrEqual(50)
        expect(intersectionObservers.every((obs) => obs.disconnected && obs.observed.size === 0)).toBe(true)
        expect(activeIntervals.size).toBe(0)
        expect(Array.from(activeTimeouts.values())).toEqual([])
        expect(vi.getTimerCount()).toBe(0)
    })

    it('aborts superseded rapid inputs via AbortController and reflects request #5 exclusively when responses arrive out of order', async () => {
        vi.useFakeTimers()

        interface DeferredRequest {
            input: TableHttpRequest
            resolve: (response: TableHttpResponse<TableRefreshPayload>) => void
            reject: (err: unknown) => void
        }
        const deferredRequests: DeferredRequest[] = []

        const httpClient: TableHttpClient = {
            request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                return new Promise((resolve, reject) => {
                    deferredRequests.push({
                        input,
                        resolve: resolve as (response: TableHttpResponse<TableRefreshPayload>) => void,
                        reject,
                    })
                })
            },
        }

        const transport = createFetchTransport({ httpClient })
        const initial = createTablePayload({
            schema: {
                name: 'race_orders',
                capabilities: { search: true },
                search: { placeholder: 'Search...', debounce_ms: 0, min_length: 1, max_length: 100 },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Name', sortable: true, searchable: true }),
            ],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [
                        { value: 'open', label: 'Open' },
                        { value: 'closed', label: 'Closed' },
                        { value: 'pending', label: 'Pending' },
                    ],
                }),
            ],
            rows: [
                createTableRow({ _key: 'init', cells: { id: 0, name: 'Initial Row' } }),
            ],
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false, httpClient } },
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        const statusSelect = wrapper.find('[data-tabula-filter="status"] select')
        const sortBtn = wrapper.find('thead th button')
        const searchInput = wrapper.find<HTMLInputElement>('input[type="search"]')

        // Fire 5 rapid state mutations within 50ms
        await statusSelect.setValue('open')
        vi.advanceTimersByTime(5)
        await sortBtn.trigger('click')
        vi.advanceTimersByTime(5)
        await statusSelect.setValue('closed')
        vi.advanceTimersByTime(5)
        await statusSelect.setValue('pending')
        vi.advanceTimersByTime(5)
        await searchInput.setValue('final-query')
        vi.advanceTimersByTime(5)
        await flushPromises()

        expect(deferredRequests).toHaveLength(5)
        expect(deferredRequests[0]?.input.signal?.aborted).toBe(true)
        expect(deferredRequests[1]?.input.signal?.aborted).toBe(true)
        expect(deferredRequests[2]?.input.signal?.aborted).toBe(true)
        expect(deferredRequests[3]?.input.signal?.aborted).toBe(true)
        expect(deferredRequests[4]?.input.signal?.aborted).toBe(false)

        // Resolve request #5 FIRST
        deferredRequests[4]!.resolve({
            status: 200,
            headers: {},
            data: {
                ...initial,
                schema: null,
                data: [createTableRow({ _key: 'r5', cells: { id: 5, name: 'Request #5 Winner' } })],
                state: { ...initial.state, search: 'final-query' },
            },
        })
        await flushPromises()
        expect(wrapper.text()).toContain('Request #5 Winner')

        // Stale request #2 rejects with AbortError, stale #3/#4/#1 resolve LAST with outdated rows
        deferredRequests[1]!.reject(new DOMException('The operation was aborted.', 'AbortError'))
        deferredRequests[2]!.resolve({
            status: 200,
            headers: {},
            data: {
                ...initial,
                schema: null,
                data: [createTableRow({ _key: 'r3', cells: { id: 3, name: 'Stale #3' } })],
                state: initial.state,
            },
        })
        deferredRequests[0]!.resolve({
            status: 200,
            headers: {},
            data: {
                ...initial,
                schema: null,
                data: [createTableRow({ _key: 'r1', cells: { id: 1, name: 'Stale Request #1' } })],
                state: initial.state,
            },
        })
        await flushPromises()

        expect(wrapper.text()).toContain('Request #5 Winner')
        expect(wrapper.text()).not.toContain('Stale Request #1')
        expect(wrapper.text()).not.toContain('Stale #3')
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('blocks premature search fetches and EditableTextCell commits during CJK IME composition', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'ime_orders',
                capabilities: { search: true, component_interactions: true },
                search: { placeholder: 'Search...', debounce_ms: 150, min_length: 1, max_length: 100 },
            },
            columns: [
                createColumnSchema({
                    key: 'notes',
                    label: 'Notes',
                    component: {
                        name: 'tabula:editable-text',
                        props: {},
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
                createColumnSchema({
                    key: 'bio',
                    label: 'Bio',
                    component: {
                        name: 'tabula:editable-text',
                        props: { multiline: true },
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    _version: 'v1',
                    cells: { notes: 'Alpha', bio: 'Line 1' },
                    _interactions: { notes: ['update'], bio: ['update'] },
                }),
            ],
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. TableToolbar search IME guard
        const searchWrapper = wrapper.find<HTMLInputElement>('input[type="search"]')
        searchWrapper.element.focus()
        searchWrapper.element.dispatchEvent(new CompositionEvent('compositionstart', { bubbles: true }))
        searchWrapper.element.value = 'ni'
        searchWrapper.element.dispatchEvent(new InputEvent('input', { bubbles: true, data: 'ni', isComposing: true }))
        searchWrapper.element.value = 'nihao'
        searchWrapper.element.dispatchEvent(new InputEvent('input', { bubbles: true, data: 'nihao', isComposing: true }))

        vi.advanceTimersByTime(500)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)

        searchWrapper.element.value = '日本語'
        searchWrapper.element.dispatchEvent(
            new CompositionEvent('compositionend', { bubbles: true, data: '日本語' }),
        )
        vi.advanceTimersByTime(200)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.search).toBe('日本語')

        // 2. EditableTextCell single-line <input> IME guard
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-cell="notes"] [data-tabula-editable-trigger]').trigger('click')
        const inlineInput = wrapper.find<HTMLInputElement>('[data-tabula-row="r1"] input[type="text"]')
        inlineInput.element.dispatchEvent(new CompositionEvent('compositionstart', { bubbles: true }))
        inlineInput.element.value = 'にほん'
        inlineInput.element.dispatchEvent(new InputEvent('input', { bubbles: true, data: 'にほん', isComposing: true }))

        await inlineInput.trigger('keydown', { key: 'Enter', isComposing: true })
        await inlineInput.trigger('keydown', { key: 'Enter' })
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="r1"] input[type="text"]').exists()).toBe(true)
        expect(transport.setCalls).toHaveLength(0)

        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: createTableRow({
                _key: 'r1',
                _version: 'v2',
                cells: { notes: '日本語', bio: 'Line 1' },
                _interactions: { notes: ['update'], bio: ['update'] },
            }),
            meta: {},
        })
        inlineInput.element.value = '日本語'
        inlineInput.element.dispatchEvent(
            new CompositionEvent('compositionend', { bubbles: true, data: '日本語' }),
        )
        await nextTick()
        await inlineInput.trigger('keydown', { key: 'Enter', isComposing: false })
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'component_interaction',
            row_key: 'r1',
            column: 'notes',
            payload: { value: '日本語' },
        })
        expect(wrapper.find('[data-tabula-row="r1"] input[type="text"]').exists()).toBe(false)

        // 3. EditableTextCell multiline <textarea> IME guard
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-cell="bio"] [data-tabula-editable-trigger]').trigger('click')
        const textarea = wrapper.find<HTMLTextAreaElement>('[data-tabula-row="r1"] textarea')
        textarea.element.dispatchEvent(new CompositionEvent('compositionstart', { bubbles: true }))
        await textarea.trigger('keydown', { key: 'Enter', ctrlKey: true, isComposing: true })
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="r1"] textarea').exists()).toBe(true)
        expect(transport.setCalls).toHaveLength(1)

        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: createTableRow({
                _key: 'r1',
                _version: 'v3',
                cells: { notes: '日本語', bio: '東京' },
                _interactions: { notes: ['update'], bio: ['update'] },
            }),
            meta: {},
        })
        textarea.element.value = '東京'
        textarea.element.dispatchEvent(
            new CompositionEvent('compositionend', { bubbles: true, data: '東京' }),
        )
        await nextTick()
        await textarea.trigger('keydown', { key: 'Enter', ctrlKey: true, isComposing: false })
        await flushPromises()
        expect(transport.setCalls).toHaveLength(2)
        expect(transport.setCalls[1]?.payload).toMatchObject({
            column: 'bio',
            payload: { value: '東京' },
        })
    })

    it('preserves active CJK IME search text in TableToolbar across reactive isFetching re-renders', async () => {
        vi.useFakeTimers()
        let resolveFilterFetch!: (payload: TableRefreshPayload) => void
        const transport = createMockTransport({
            getHandler: () =>
                new Promise<TableRefreshPayload>((resolve) => {
                    resolveFilterFetch = resolve
                }),
        })
        const payload = createTablePayload({
            schema: {
                name: 'ime_rerender_orders',
                capabilities: { search: true },
                search: { placeholder: 'Search...', debounce_ms: 150, min_length: 1, max_length: 100 },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name', sortable: true })],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'open', label: 'Open' }],
                }),
            ],
            rows: [createTableRow({ _key: 'r1', cells: { name: 'Alpha' } })],
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        const searchWrapper = wrapper.find<HTMLInputElement>('input[type="search"]')
        searchWrapper.element.focus()
        searchWrapper.element.dispatchEvent(new CompositionEvent('compositionstart', { bubbles: true }))
        searchWrapper.element.value = 'にほん'
        searchWrapper.element.dispatchEvent(
            new InputEvent('input', { bubbles: true, data: 'にほん', isComposing: true }),
        )

        vi.advanceTimersByTime(300)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)
        expect(searchWrapper.element.value).toBe('にほん')

        // Flip tableState.isFetching -> true via filter trigger while IME composition is active
        await wrapper.find('[data-tabula-filter="status"] select').setValue('open')
        await nextTick()

        expect(wrapper.find('[data-tabula-toolbar]').text()).toContain('Updating…')
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.search).toBe('')
        expect(searchWrapper.element.value).toBe('にほん')

        // Flip tableState.isFetching -> false while IME composition is still active
        transport.setGetHandler(undefined)
        resolveFilterFetch({
            ...payload,
            schema: null,
            state: { ...payload.state, filters: { status: 'open' } },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-toolbar]').text()).not.toContain('Updating…')
        expect(transport.getCalls).toHaveLength(1)
        expect(searchWrapper.element.value).toBe('にほん')

        // Commit IME composition -> triggers search fetch with committed text
        searchWrapper.element.value = '日本語'
        searchWrapper.element.dispatchEvent(
            new CompositionEvent('compositionend', { bubbles: true, data: '日本語' }),
        )
        vi.advanceTimersByTime(200)
        await flushPromises()

        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.search).toBe('日本語')
        expect(searchWrapper.element.value).toBe('日本語')
    })

    it('pauses smart polling on visibilityState=hidden and open overlays, issuing a single catch-up fetch on visible', async () => {
        vi.useFakeTimers()
        const visSpy = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible')
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'smart_poll_table',
                poll_interval_ms: 5000,
                poll_include: [],
                command_palette: true,
                capabilities: { exports: true },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1 initial interval tick
        vi.advanceTimersByTime(5100)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)

        // Tab hidden for 15s (3 missed intervals) -> 0 polls fired
        visSpy.mockReturnValue('hidden')
        document.dispatchEvent(new Event('visibilitychange'))
        vi.advanceTimersByTime(15000)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)

        // Return to visible -> single immediate catch-up fetch (no burst)
        visSpy.mockReturnValue('visible')
        document.dispatchEvent(new Event('visibilitychange'))
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)

        // Open export modal overlay -> pauses polling
        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(true)

        vi.advanceTimersByTime(15000)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)

        // Close export modal -> resumes polling
        await wrapper.find('[data-tabula-export-modal] button[aria-label="Close dialog"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(false)

        vi.advanceTimersByTime(5100)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(3)

        // Open command palette overlay -> pauses polling
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-palette]').exists()).toBe(true)

        vi.advanceTimersByTime(10000)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(3)

        await wrapper.find('[data-tabula-command-palette-close]').trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(5100)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(4)
    })

    it('absorbs broadcast storms without disrupting active edits and prevents circular TableLinkBus loops', async () => {
        vi.useFakeTimers()

        const channelListeners = new Map<string, Array<(payload: Record<string, unknown>) => void>>()
        const echoChannel: TabulaEchoChannel = {
            listen(event, cb) {
                const list = channelListeners.get(event) ?? []
                list.push(cb)
                channelListeners.set(event, list)
                return echoChannel
            },
            stopListening: vi.fn(),
        }
        const echoClient: TabulaEchoClient = {
            channel: vi.fn().mockReturnValue(echoChannel),
            private: vi.fn().mockReturnValue(echoChannel),
            leave: vi.fn(),
        }

        // 1A. Broadcast auto_refresh storm during active batch edit -> deferred & coalesced to 1 refresh after discard
        const autoTransport = createMockTransport()
        const autoPayload = createTablePayload({
            schema: {
                name: 'storm_auto_orders',
                capabilities: { batch_cell_editing: true, component_interactions: true },
                broadcast: {
                    channel: 'orders',
                    events: ['OrderUpdated'],
                    mode: 'auto_refresh',
                },
            },
            columns: [
                createColumnSchema({
                    key: 'notes',
                    label: 'Notes',
                    component: {
                        name: 'tabula:editable-text',
                        props: {},
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'o1',
                    _version: 'v1',
                    cells: { notes: 'Original' },
                    _interactions: { notes: ['update'] },
                }),
            ],
        })

        const autoWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: autoPayload,
                    transport: autoTransport,
                    options: { syncUrl: false, echo: echoClient },
                },
            }),
        )

        await autoWrapper.find('[data-tabula-batch-toggle]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await autoWrapper.find('[data-tabula-row="o1"] [data-tabula-editable-trigger]').trigger('click')
        const autoInput = autoWrapper.find('[data-tabula-row="o1"] input[type="text"]')
        await autoInput.setValue('Draft In Progress')
        await autoInput.trigger('keydown', { key: 'Enter' })
        expect(autoWrapper.find('[data-tabula-row="o1"] [data-tabula-cell-dirty="true"]').exists()).toBe(true)

        const autoListeners = channelListeners.get('OrderUpdated') ?? []
        for (let i = 0; i < 40; i++) {
            autoListeners.forEach((cb) => cb({ seq: i }))
        }
        vi.advanceTimersByTime(5000)
        await flushPromises()

        expect(autoTransport.refreshCalls).toHaveLength(0)
        expect(autoWrapper.find('[data-tabula-row="o1"]').text()).toContain('Draft In Progress')

        await autoWrapper.find('[data-tabula-batch-discard]').trigger('click')
        await flushPromises()
        expect(autoTransport.refreshCalls).toHaveLength(1)

        // 1B. Broadcast patch_row fallback storm (no row payload) while unsaved edits exist -> deferred safely
        channelListeners.clear()
        const patchTransport = createMockTransport()
        const patchWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: {
                        ...autoPayload,
                        schema: {
                            ...autoPayload.schema,
                            name: 'storm_patch_orders',
                            broadcast: {
                                channel: 'orders',
                                events: ['OrderUpdated'],
                                mode: 'patch_row',
                            },
                        },
                    },
                    transport: patchTransport,
                    options: { syncUrl: false, echo: echoClient },
                },
            }),
        )

        await patchWrapper.find('[data-tabula-batch-toggle]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await patchWrapper.find('[data-tabula-row="o1"] [data-tabula-editable-trigger]').trigger('click')
        const patchInput = patchWrapper.find('[data-tabula-row="o1"] input[type="text"]')
        await patchInput.setValue('Staged Edit Safe')
        await patchInput.trigger('keydown', { key: 'Enter' })

        const patchListeners = channelListeners.get('OrderUpdated') ?? []
        for (let i = 0; i < 40; i++) {
            patchListeners.forEach((cb) => cb({ row_key: 'o1', event_type: 'updated' }))
        }
        await flushPromises()
        expect(patchTransport.refreshCalls).toHaveLength(0)
        expect(patchWrapper.find('[data-tabula-row="o1"]').text()).toContain('Staged Edit Safe')

        // 1C. Broadcast banner storm -> coalesces count cleanly without auto GETs
        channelListeners.clear()
        const bannerTransport = createMockTransport()
        const bannerWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: {
                        ...autoPayload,
                        schema: {
                            ...autoPayload.schema,
                            name: 'storm_banner_orders',
                            broadcast: {
                                channel: 'orders',
                                events: ['OrderUpdated'],
                                mode: 'banner',
                            },
                        },
                    },
                    transport: bannerTransport,
                    options: { syncUrl: false, echo: echoClient },
                },
            }),
        )
        const bannerListeners = channelListeners.get('OrderUpdated') ?? []
        for (let i = 0; i < 40; i++) {
            bannerListeners.forEach((cb) => cb({ seq: i }))
        }
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(bannerTransport.getCalls).toHaveLength(0)
        expect(bannerWrapper.find('[data-tabula-realtime-banner]').text()).toContain('40 new updates available')

        // 2A. TableLinkBus rapid 20-master-row switching storm settles on final row cleanly
        const masterRows = Array.from({ length: 20 }, (_, i) =>
            createTableRow({
                _key: `cust_${i + 1}`,
                cells: { code: `CODE-${i + 1}` },
            }),
        )
        const masterTransport = createMockTransport()
        const detailTransport = createMockTransport()

        const masterWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: createTablePayload({
                        schema: { name: 'storm_customers' },
                        columns: [createColumnSchema({ key: 'code', label: 'Code' })],
                        rows: masterRows,
                    }),
                    transport: masterTransport,
                    options: { syncUrl: false },
                },
            }),
        )

        const detailWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: createTablePayload({
                        schema: {
                            name: 'storm_customer_orders',
                            linked_from: {
                                source_table: 'storm_customers',
                                target_filter: 'customer_code',
                                source_key: 'code',
                                empty_behavior: 'show_empty',
                            },
                        },
                        columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
                        filters: [
                            createFilterSchema({
                                key: 'customer_code',
                                label: 'Customer',
                                type: 'text',
                            }),
                        ],
                        rows: [createTableRow({ _key: 'ord_1', cells: { order_number: 'ORD-1' } })],
                    }),
                    transport: detailTransport,
                    options: { syncUrl: false },
                },
            }),
        )

        for (let i = 1; i <= 20; i++) {
            await masterWrapper.find(`[data-tabula-row="cust_${i}"]`).trigger('click')
        }
        await flushPromises()

        expect(detailWrapper.find('[data-tabula-linked-empty]').exists()).toBe(false)
        expect(detailTransport.getCalls.at(-1)?.state.filters['customer_code']).toBe('CODE-20')

        // Re-publishing identical row object reference does not emit extra GETs
        const countBeforeDedup = detailTransport.getCalls.length
        tableLinkBus.publish('storm_customers', masterRows[19]!)
        await flushPromises()
        expect(detailTransport.getCalls).toHaveLength(countBeforeDedup)

        // 2B. Mutual A <-> B link cycle configuration causes zero circular loops
        const alphaTransport = createMockTransport()
        const betaTransport = createMockTransport()
        const alphaWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: createTablePayload({
                        schema: {
                            name: 'cycle_alpha',
                            capabilities: { row_selection: true },
                            linked_from: {
                                source_table: 'cycle_beta',
                                target_filter: 'beta_id',
                                source_key: '_key',
                                empty_behavior: 'show_empty',
                            },
                        },
                        columns: [createColumnSchema({ key: 'title', label: 'Title' })],
                        filters: [createFilterSchema({ key: 'beta_id', label: 'Beta', type: 'text' })],
                        rows: [createTableRow({ _key: 'a1', cells: { title: 'Alpha 1' } })],
                    }),
                    transport: alphaTransport,
                    options: { syncUrl: false },
                },
            }),
        )
        const betaWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: createTablePayload({
                        schema: {
                            name: 'cycle_beta',
                            capabilities: { row_selection: true },
                            linked_from: {
                                source_table: 'cycle_alpha',
                                target_filter: 'alpha_id',
                                source_key: '_key',
                                empty_behavior: 'show_empty',
                            },
                        },
                        columns: [createColumnSchema({ key: 'title', label: 'Title' })],
                        filters: [createFilterSchema({ key: 'alpha_id', label: 'Alpha', type: 'text' })],
                        rows: [createTableRow({ _key: 'b1', cells: { title: 'Beta 1' } })],
                    }),
                    transport: betaTransport,
                    options: { syncUrl: false },
                },
            }),
        )

        await betaWrapper.find('[data-tabula-row="b1"]').trigger('click')
        await flushPromises()
        await alphaWrapper.find('[data-tabula-row="a1"]').trigger('click')
        await flushPromises()

        expect(alphaTransport.getCalls.length).toBeLessThanOrEqual(2)
        expect(betaTransport.getCalls.length).toBeLessThanOrEqual(2)
    }, 15_000)

    it('recovers cleanly from offline batch-edit partial failures while retaining failed dirty cells and inline errors', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'batch_partial_orders',
                capabilities: {
                    batch_cell_editing: true,
                    component_interactions: true,
                },
            },
            columns: [
                createColumnSchema({
                    key: 'notes',
                    label: 'Notes',
                    component: {
                        name: 'tabula:editable-text',
                        props: {},
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'row-1',
                    _version: 'v1',
                    cells: { notes: 'Original 1' },
                    _interactions: { notes: ['update'] },
                }),
                createTableRow({
                    _key: 'row-2',
                    _version: 'v1',
                    cells: { notes: 'Original 2' },
                    _interactions: { notes: ['update'] },
                }),
            ],
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        // Enable batch edit mode & stage edits on row-1 ('Valid Value') and row-2 ('' invalid)
        await wrapper.find('[data-tabula-batch-toggle]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-row="row-1"] [data-tabula-editable-trigger]').trigger('click')
        const input1 = wrapper.find('[data-tabula-row="row-1"] input[type="text"]')
        await input1.setValue('Valid Value')
        await input1.trigger('keydown', { key: 'Enter' })

        await wrapper.find('[data-tabula-row="row-2"] [data-tabula-editable-trigger]').trigger('click')
        const input2 = wrapper.find('[data-tabula-row="row-2"] input[type="text"]')
        await input2.setValue('')
        await input2.trigger('keydown', { key: 'Enter' })

        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(2)

        // Go offline -> clicking Save shows offline banner, keeps 2 dirty cells, 0 POSTs
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: false,
        })
        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-offline-banner]').exists()).toBe(true)
        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(2)
        expect(transport.setCalls).toHaveLength(0)

        // Come back online -> mock HTTP 200 partial batch response where row-1 succeeds and row-2 fails validation
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: true,
        })
        const updatedRow1 = createTableRow({
            _key: 'row-1',
            _version: 'v2',
            cells: { notes: 'Valid Value' },
            _interactions: { notes: ['update'] },
        })
        const partialResponse: BatchComponentInteractionResponse = {
            ok: false,
            partial: true,
            updated_rows: [updatedRow1],
            count: 1,
            errors: { 'changes.1.payload.value': ['Value is required.'] },
            cell_errors: { 'row-2:notes': ['Value is required.'] },
            conflicts: [],
        }
        transport.enqueueSetResponse(partialResponse)

        await wrapper.find('[data-tabula-batch-retry]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        // row-1 committed and cleared dirty highlight
        expect(
            wrapper.find('[data-tabula-row="row-1"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(false)
        expect(wrapper.find('[data-tabula-row="row-1"]').text()).toContain('Valid Value')

        // row-2 remains dirty, shows inline error, and Retry button remains available
        expect(
            wrapper.find('[data-tabula-row="row-2"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)
        expect(wrapper.find('[data-tabula-row="row-2"] [role="alert"]').text()).toContain(
            'Value is required.',
        )
        expect(wrapper.find('[data-tabula-batch-retry]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('1 unsaved change')

        // Fix row-2 and commit cleanly -> 0 dirty cells remaining
        await wrapper.find('[data-tabula-row="row-2"] [data-tabula-editable-trigger]').trigger('click')
        const input2Fix = wrapper.find('[data-tabula-row="row-2"] input[type="text"]')
        await input2Fix.setValue('Fixed Value')
        await input2Fix.trigger('keydown', { key: 'Enter' })

        const updatedRow2 = createTableRow({
            _key: 'row-2',
            _version: 'v2',
            cells: { notes: 'Fixed Value' },
            _interactions: { notes: ['update'] },
        })
        transport.enqueueSetResponse({
            ok: true,
            partial: false,
            updated_rows: [updatedRow2],
            count: 1,
            errors: {},
            cell_errors: {},
            conflicts: [],
        } satisfies BatchComponentInteractionResponse)

        const retryOrSaveBtn = wrapper.find('[data-tabula-batch-retry]').exists()
            ? wrapper.find('[data-tabula-batch-retry]')
            : wrapper.find('[data-tabula-batch-save]')
        await retryOrSaveBtn.trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(2)
        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-row="row-2"]').text()).toContain('Fixed Value')
        expect(wrapper.find('[data-tabula-batch-done]').exists()).toBe(true)

        // Also verify partial HTTP 200 version conflict refreshes row _version on retained dirty cell for next retry
        await wrapper.find('[data-tabula-row="row-2"] [data-tabula-editable-trigger]').trigger('click')
        const input2Conflict = wrapper.find('[data-tabula-row="row-2"] input[type="text"]')
        await input2Conflict.setValue('Retry After Conflict')
        await input2Conflict.trigger('keydown', { key: 'Enter' })

        const freshConflictRow2 = createTableRow({
            _key: 'row-2',
            _version: 'v9',
            cells: { notes: 'Concurrent Server Edit' },
            _interactions: { notes: ['update'] },
        })
        transport.enqueueSetResponse({
            ok: false,
            partial: true,
            updated_rows: [],
            count: 0,
            errors: {},
            cell_errors: { 'row-2:notes': ['Record changed concurrently.'] },
            conflicts: [
                {
                    index: 0,
                    row_key: 'row-2',
                    column: 'notes',
                    row: freshConflictRow2,
                },
            ],
        } satisfies BatchComponentInteractionResponse)

        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-row="row-2"] [data-tabula-cell-dirty="true"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-row="row-2"] [role="alert"]').text()).toContain(
            'Record changed concurrently.',
        )
        expect(wrapper.find('[data-tabula-batch-retry]').exists()).toBe(true)

        transport.enqueueSetResponse({
            ok: true,
            partial: false,
            updated_rows: [
                createTableRow({
                    _key: 'row-2',
                    _version: 'v10',
                    cells: { notes: 'Retry After Conflict' },
                    _interactions: { notes: ['update'] },
                }),
            ],
            count: 1,
            errors: {},
            cell_errors: {},
            conflicts: [],
        } satisfies BatchComponentInteractionResponse)

        await wrapper.find('[data-tabula-batch-retry]').trigger('click')
        await flushPromises()

        expect(transport.setCalls[3]?.payload).toMatchObject({
            operation: 'batch_component_interaction',
            changes: [
                expect.objectContaining({
                    row_key: 'row-2',
                    column: 'notes',
                    version: 'v9',
                    payload: { value: 'Retry After Conflict' },
                }),
            ],
        })
        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-row="row-2"]').text()).toContain('Retry After Conflict')
    })

    it('reconciles columnVisibility, columnOrder, columnPinning, and columnSizing on mid-session schema drift', async () => {
        const transport = createMockTransport()
        const initialPayload = createTablePayload({
            schema: { name: 'drift_orders' },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', pinnable: true, sortable: true }),
                createColumnSchema({ key: 'legacy_col', label: 'Legacy', pinnable: true }),
                createColumnSchema({ key: 'status', label: 'Status', pinnable: false, toggleable: true }),
            ],
            rows: [
                createTableRow({
                    _key: '1',
                    cells: { id: 1, legacy_col: 'old', status: 'open' },
                }),
            ],
        })

        const initialSource = shallowRef(initialPayload)
        const scope = trackScope(effectScope())
        let table!: ReturnType<typeof useServerTable>
        scope.run(() => {
            table = useServerTable(() => initialSource.value, { transport, syncUrl: false })
        })

        table.setColumnVisible('status', false)
        table.pinColumn('legacy_col', 'left')
        table.pinColumn('id', 'left')
        table.reorderColumns(['legacy_col', 'status', 'id'])
        table.autoFitColumn('legacy_col', 180)
        table.autoFitColumn('id', 140)

        expect(table.columnVisibility.value).toEqual({
            id: true,
            legacy_col: true,
            status: false,
        })
        expect(table.columnOrder.value).toEqual(['legacy_col', 'status', 'id'])
        expect(table.columnPinning.value).toEqual({
            start: ['legacy_col', 'id'],
            end: [],
        })
        expect(table.columnSizing.value).toEqual({
            legacy_col: 180,
            id: 140,
        })

        const driftedSchema = {
            ...initialPayload.schema,
            schema_version: 2,
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', pinnable: false, sortable: true }),
                createColumnSchema({ key: 'status', label: 'Status', pinnable: false, toggleable: true }),
                createColumnSchema({
                    key: 'visible_added',
                    label: 'Visible Added',
                    pinnable: true,
                    hidden_by_default: false,
                }),
                createColumnSchema({
                    key: 'hidden_added',
                    label: 'Hidden Added',
                    hidden_by_default: true,
                }),
            ],
        }

        transport.enqueueGetResponse({
            ...initialPayload,
            schema_hash: 'drifted-hash-v2',
            schema: driftedSchema,
            data: [
                createTableRow({
                    _key: '1',
                    cells: { id: 1, status: 'open', visible_added: 'new', hidden_added: 'secret' },
                }),
            ],
            state: { ...initialPayload.state, page: 2 },
        })

        table.setPage(2)
        await flushPromises()

        expect(table.columnVisibility.value).toEqual({
            id: true,
            status: false,
            visible_added: true,
            hidden_added: false,
        })
        expect(Object.keys(table.columnVisibility.value)).not.toContain('legacy_col')
        expect(table.columnOrder.value).toEqual(['status', 'id', 'visible_added', 'hidden_added'])
        expect(table.columnPinning.value).toEqual({ start: [], end: [] })
        expect(table.columnSizing.value).toEqual({ id: 140 })
        expect(Object.keys(table.columnSizing.value)).not.toContain('legacy_col')

        // Same-table initial prop drift also reconciles pinning survival, non-toggleable visibility, and sizing bounds
        table.pinColumn('visible_added', 'right')
        initialSource.value = {
            ...initialPayload,
            schema_hash: 'drifted-hash-v3',
            schema: {
                ...driftedSchema,
                schema_version: 3,
                columns: [
                    createColumnSchema({
                        key: 'id',
                        label: 'ID',
                        pinnable: false,
                        min_width: '160px',
                    }),
                    createColumnSchema({
                        key: 'status',
                        label: 'Status',
                        pinnable: false,
                        toggleable: false,
                        hidden_by_default: false,
                    }),
                    createColumnSchema({
                        key: 'visible_added',
                        label: 'Visible Added',
                        pinnable: true,
                        hidden_by_default: false,
                    }),
                ],
            },
        }
        await nextTick()

        expect(table.columnVisibility.value).toEqual({
            id: true,
            status: true,
            visible_added: true,
        })
        expect(table.columnOrder.value).toEqual(['status', 'id', 'visible_added'])
        expect(table.columnPinning.value).toEqual({ start: [], end: ['visible_added'] })
        expect(table.columnSizing.value).toEqual({ id: 160 })
    })
})

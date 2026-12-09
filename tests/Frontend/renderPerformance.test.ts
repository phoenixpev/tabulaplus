import type { RowSelectionState } from '@tanstack/vue-table'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, h, nextTick, onUpdated, ref, type EffectScope } from 'vue'
import EditableDateCell from '../../resources/js/cells/EditableDateCell.vue'
import TextCell from '../../resources/js/cells/TextCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import DataTable from '../../resources/js/components/DataTable.vue'
import DataTableContent from '../../resources/js/components/DataTableContent.vue'
import { buildRowCellProps, getRowCellInvoker } from '../../resources/js/components/rowHelpers'
import { useRowLocking } from '../../resources/js/composables/useRowLocking'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { computeNumericColumnStats } from '../../resources/js/composables/useTableActions'
import { useVirtualMeasurement } from '../../resources/js/composables/useVirtualMeasurement'
import {
    formatDate,
    formatMoney,
    formatNumber,
    getCachedDateFormatter,
    getCachedNumberFormatter,
} from '../../resources/js/formatters'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { TableGroupItem, TableRow } from '../../resources/js/types/wire'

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

describe('SPEC-06: Frontend Render, Virtual Scroll, Resize Storm & Formatter Performance', () => {
    const wrappers: VueWrapper[] = []
    const scopes: EffectScope[] = []

    function trackWrapper<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper)
        return wrapper
    }

    function trackScope(scope: EffectScope): EffectScope {
        scopes.push(scope)
        return scope
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (wrappers.length > 0) {
            wrappers.pop()?.unmount()
        }
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('keeps unaffected cell components at 0 onUpdated calls across 100x10 selection toggles and caches row invokers via WeakMap', async () => {
        const updateCounts = new Map<string, number>()

        const CountingCell = defineComponent({
            name: 'CountingCell',
            props: {
                value: { required: true },
                row: { type: Object, required: true },
                column: { type: Object, required: true },
                componentProps: { type: Object, required: true },
                rowProps: { type: Object, required: false },
                allowedInteractions: { type: Array, required: true },
                isBusy: { type: Boolean, required: true },
                error: { type: String, required: false },
                invoke: { type: Function, required: true },
                validate: { type: Function, required: false },
            },
            setup(props) {
                onUpdated(() => {
                    const key = `${(props.row as TableRow)._key}:${(props.column as { key: string }).key}`
                    updateCounts.set(key, (updateCounts.get(key) ?? 0) + 1)
                })
                return () => h('span', String(props.value ?? ''))
            },
        })

        const columns = Array.from({ length: 10 }, (_, colIdx) =>
            createColumnSchema({
                key: `col_${colIdx}`,
                label: `Col ${colIdx}`,
                component: {
                    name: 'test:counting',
                    props: { unit: colIdx },
                    interactions: [],
                },
            }),
        )

        const rows = Array.from({ length: 100 }, (_, rowIdx) => {
            const cells: Record<string, unknown> = {}
            for (let c = 0; c < 10; c++) {
                cells[`col_${c}`] = `R${rowIdx + 1}-C${c}`
            }
            return createTableRow({
                _key: `r_${rowIdx + 1}`,
                cells,
            })
        })

        const payload = createTablePayload({
            schema: {
                name: 'perf_100x10',
                capabilities: { row_selection: true },
                selection: {
                    enabled: true,
                    select_all_matching: false,
                    summaries: [],
                    match_columns: [],
                    match_reason: null,
                    pin_selected_rows: false,
                },
            },
            columns,
            rows,
            state: { per_page: 100 },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 100,
                from: 1,
                to: 100,
                total: 100,
                last_page: 1,
            },
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: payload,
                    transport: createMockTransport(),
                    options: {
                        syncUrl: false,
                        components: { 'test:counting': CountingCell },
                    },
                },
            }),
        )
        await flushPromises()
        await nextTick()
        updateCounts.clear()

        // Toggle selection on row 1
        const row1Checkbox = wrapper.find('[data-tabula-row="r_1"] input[type="checkbox"]')
        expect(row1Checkbox.exists()).toBe(true)
        await row1Checkbox.setValue(true)
        await nextTick()

        // Assert zero onUpdated calls on all 990 unaffected cells (and row 1 cells as well)
        let unaffectedUpdates = 0
        for (let r = 2; r <= 100; r++) {
            for (let c = 0; c < 10; c++) {
                unaffectedUpdates += updateCounts.get(`r_${r}:col_${c}`) ?? 0
            }
        }
        expect(unaffectedUpdates).toBe(0)
        expect(updateCounts.size).toBe(0)

        // Direct rowHelpers identity & WeakMap non-sharing checks
        let capturedTable!: UseServerTableReturn
        const scope = trackScope(effectScope())
        scope.run(() => {
            capturedTable = useServerTable(payload, { syncUrl: false })
        })

        const col0 = payload.schema.columns[0]!
        const baseRow = payload.data[0]!
        const firstProps = buildRowCellProps(capturedTable, baseRow, col0)
        const secondProps = buildRowCellProps(capturedTable, baseRow, col0)
        expect(secondProps.invoke).toBe(firstProps.invoke)
        expect(secondProps.validate).toBe(firstProps.validate)
        expect(secondProps.componentProps).toBe(col0.component.props)
        expect(secondProps.allowedInteractions).toBe(firstProps.allowedInteractions)
        expect(getRowCellInvoker(capturedTable, baseRow, col0.key)).toBe(firstProps.invoke)

        // Fresh row object receives fresh invoker rather than leaking stale row references
        const replacementRow = createTableRow({ _key: 'r_1', cells: { ...baseRow.cells } })
        const replacedProps = buildRowCellProps(capturedTable, replacementRow, col0)
        expect(replacedProps.invoke).not.toBe(firstProps.invoke)
    }, 15_000)

    it('absorbs 100 consecutive columnSizing drag updates with 0 ResizeObserver recreations and 1 debounced localStorage write plus unload/reset handling', async () => {
        vi.useFakeTimers()

        let resizeObserverCreations = 0
        class CountingResizeObserver {
            observe(): void {}
            unobserve(): void {}
            disconnect(): void {}
        }
        const ResizeObserverMock = vi.fn(function CountingObserver(this: CountingResizeObserver) {
            resizeObserverCreations++
            return new CountingResizeObserver()
        })
        vi.stubGlobal('ResizeObserver', ResizeObserverMock)

        const setItemSpy = vi.spyOn(Storage.prototype, 'setItem')

        const payload = createTablePayload({
            schema: {
                name: 'resize_storm_table',
                preference_driver: 'client',
                capabilities: { column_resizing: true },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name', resizable: true, width: '160px' }),
                createColumnSchema({ key: 'email', label: 'Email', resizable: true, width: '200px' }),
            ],
            dynamic: { client_storage_scope: 'scope_perf' },
            rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', email: 'a@test.com' } })],
        })

        let exposedTable!: UseServerTableReturn
        const wrapper = trackWrapper(
            mount(DataTableContent, {
                props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
                slots: {
                    toolbar: (slotProps: { table: UseServerTableReturn }) => {
                        exposedTable = slotProps.table
                        return h('div', { 'data-perf-toolbar': '1' })
                    },
                },
                attachTo: document.body,
            }),
        )
        await flushPromises()
        await nextTick()

        const initialObservers = resizeObserverCreations
        expect(initialObservers).toBeGreaterThanOrEqual(1)
        setItemSpy.mockClear()

        // Begin active column resize drag on column 'name'
        const resizeHandle = wrapper.find('[data-tabula-resize-handle="name"]')
        expect(resizeHandle.exists()).toBe(true)
        await resizeHandle.trigger('mousedown', { clientX: 160 })

        // Simulate 100 consecutive 60Hz columnSizing updates during drag
        for (let i = 1; i <= 100; i++) {
            exposedTable.columnSizing.value = { name: 160 + i }
            await nextTick()
        }

        document.dispatchEvent(new MouseEvent('mouseup', { clientX: 260 }))
        await nextTick()

        // Zero extra ResizeObserver constructions during the 100 updates
        expect(resizeObserverCreations).toBe(initialObservers)
        // Zero synchronous localStorage writes before debounce expires
        expect(setItemSpy).toHaveBeenCalledTimes(0)

        // Advance past 200ms debounce -> exactly 1 coalesced write with final width 260
        vi.advanceTimersByTime(220)
        expect(setItemSpy).toHaveBeenCalledTimes(1)
        const stored = JSON.parse(
            window.localStorage.getItem('tabula:scope_perf:resize_storm_table:v1') ?? '{}',
        ) as { columns?: { widths?: Record<string, number> } }
        expect(stored.columns?.widths?.['name']).toBe(260)

        // Pending write flushes immediately on beforeunload
        setItemSpy.mockClear()
        exposedTable.columnSizing.value = { name: 288 }
        await nextTick()
        expect(setItemSpy).toHaveBeenCalledTimes(0)
        window.dispatchEvent(new Event('beforeunload'))
        expect(setItemSpy).toHaveBeenCalledTimes(1)
        const unloadStored = JSON.parse(
            window.localStorage.getItem('tabula:scope_perf:resize_storm_table:v1') ?? '{}',
        ) as { columns?: { widths?: Record<string, number> } }
        expect(unloadStored.columns?.widths?.['name']).toBe(288)

        // Pending write is cancelled when resetPreferences() is called (never resurrects defaults)
        setItemSpy.mockClear()
        exposedTable.columnSizing.value = { name: 310 }
        await nextTick()
        await exposedTable.resetPreferences()
        vi.advanceTimersByTime(300)
        expect(setItemSpy).toHaveBeenCalledTimes(0)
        expect(window.localStorage.getItem('tabula:scope_perf:resize_storm_table:v1')).toBeNull()

        // Pending write flushes cleanly on scope disposal (unmount)
        exposedTable.columnSizing.value = { name: 333 }
        await nextTick()
        expect(setItemSpy).toHaveBeenCalledTimes(0)
        wrapper.unmount()
        expect(setItemSpy).toHaveBeenCalledTimes(1)
        const disposeStored = JSON.parse(
            window.localStorage.getItem('tabula:scope_perf:resize_storm_table:v1') ?? '{}',
        ) as { columns?: { widths?: Record<string, number> } }
        expect(disposeStored.columns?.widths?.['name']).toBe(333)
        expect(vi.getTimerCount()).toBe(0)
    })

    it('keeps DataTableContent render & table.rows stable across 50 in-chunk virtual scroll ticks and skips getBoundingClientRect on already-measured unexpanded rows', async () => {
        vi.useFakeTimers()

        const makeVirtualChunkRows = (offset: number, count: number) =>
            Array.from({ length: count }, (_, idx) => {
                const n = offset + idx + 1
                return createTableRow({
                    _key: `v_${n}`,
                    cells: { id: n, name: `Row ${n}` },
                })
            })

        const basePayload = createTablePayload({
            schema: {
                name: 'virtual_perf',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'name', label: 'Name' }),
            ],
            rows: makeVirtualChunkRows(0, 200),
            meta: {
                mode: 'none',
                per_page: 200,
                total: 1000,
                from: 1,
                to: 200,
                virtual: { offset: 0, limit: 200, total: 1000 },
            },
        })

        const transport = createMockTransport({
            getHandler: ({ rangeOffset = 0, rangeLimit = 200 }) => ({
                ...basePayload,
                schema: null,
                data: makeVirtualChunkRows(rangeOffset, rangeLimit),
                meta: {
                    mode: 'none',
                    current_page: 1,
                    per_page: rangeLimit,
                    from: rangeOffset + 1,
                    to: rangeOffset + rangeLimit,
                    total: 1000,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: rangeOffset > 0,
                    virtual: { offset: rangeOffset, limit: rangeLimit, total: 1000 },
                },
            }),
        })

        let toolbarSlotRenders = 0
        let exposedTable!: UseServerTableReturn
        const wrapper = trackWrapper(
            mount(DataTableContent, {
                props: { initial: basePayload, transport, options: { syncUrl: false } },
                slots: {
                    toolbar: (slotProps: { table: UseServerTableReturn }) => {
                        toolbarSlotRenders++
                        exposedTable = slotProps.table
                        return h('div', { 'data-perf-toolbar': '1' })
                    },
                },
            }),
        )
        await flushPromises()
        await nextTick()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement

        const initialToolbarRenders = toolbarSlotRenders
        expect(initialToolbarRenders).toBeGreaterThanOrEqual(1)
        const initialRowsRef = exposedTable.rows.value
        let rowsRecomputes = 0
        let prevRows = initialRowsRef

        // 50 single-row virtual scroll ticks strictly within chunk 0 [0..199]
        for (let tick = 1; tick <= 50; tick++) {
            scrollEl.scrollTop = tick * 44
            await scrollContainer.trigger('scroll')
            vi.advanceTimersByTime(20)
            await flushPromises()
            await nextTick()
            if (exposedTable.rows.value !== prevRows) {
                rowsRecomputes++
                prevRows = exposedTable.rows.value
            }
        }

        // DataTableContent chrome did NOT re-render, table.rows did NOT recompute in-chunk,
        // AND TablePagination still reactively displays the updated virtual position!
        expect(toolbarSlotRenders).toBe(initialToolbarRenders)
        expect(rowsRecomputes).toBe(0)
        expect(exposedTable.rows.value).toBe(initialRowsRef)
        expect(exposedTable.virtualWindow.value.start).toBe(50)
        expect(wrapper.find('[data-tabula-virtual-position]').text()).toContain('51')

        // Crossing into chunk 1 [200..399] triggers chunk load + updates rows once chunk arrives
        scrollEl.scrollTop = 210 * 44
        await scrollContainer.trigger('scroll')
        vi.advanceTimersByTime(20)
        await flushPromises()
        await nextTick()
        expect(exposedTable.rows.value).not.toBe(initialRowsRef)
        vi.useRealTimers()

        // useVirtualMeasurement skips getBoundingClientRect on already-measured unexpanded rows,
        // while still re-measuring expanded and freshly collapsed rows.
        const tableEl = document.createElement('table')
        const tbody = document.createElement('tbody')
        tableEl.appendChild(tbody)

        const rectCounts = new Map<string, number>()
        const rowHeights = new Map<string, number>([
            ['0', 44],
            ['1', 44],
            ['2', 44],
            ['3', 44],
        ])
        function makeVirtualTr(index: string): HTMLTableRowElement {
            const tr = document.createElement('tr')
            tr.setAttribute('data-tabula-virtual-index', index)
            tr.setAttribute('data-tabula-row', `v_${index}`)
            vi.spyOn(tr, 'getBoundingClientRect').mockImplementation(() => {
                rectCounts.set(index, (rectCounts.get(index) ?? 0) + 1)
                return {
                    height: rowHeights.get(index) ?? 44,
                    width: 500,
                    top: 0,
                    bottom: rowHeights.get(index) ?? 44,
                    left: 0,
                    right: 500,
                    x: 0,
                    y: 0,
                    toJSON: () => ({}),
                }
            })
            return tr
        }

        const tr0 = makeVirtualTr('0')
        const tr1 = makeVirtualTr('1')
        const tr2 = makeVirtualTr('2')
        tbody.append(tr0, tr1, tr2)

        const measurement = useVirtualMeasurement({
            isActive: () => true,
            getTable: () => tableEl,
            fallbackEstimate: () => 44,
        })

        // Initial pass measures rows 0, 1, 2
        measurement.measure()
        expect([rectCounts.get('0'), rectCounts.get('1'), rectCounts.get('2')]).toEqual([1, 1, 1])

        // Scroll tick adds row 3 while rows 1 & 2 stay in DOM -> skips 1 & 2, measures only row 3
        tr0.remove()
        const tr3 = makeVirtualTr('3')
        tbody.appendChild(tr3)
        measurement.measure()
        expect([rectCounts.get('1'), rectCounts.get('2'), rectCounts.get('3')]).toEqual([1, 1, 1])

        // Expanding row 2 re-measures row 2 + detail row
        const detailTr = document.createElement('tr')
        detailTr.setAttribute('data-tabula-expanded-row', 'v_2')
        vi.spyOn(detailTr, 'getBoundingClientRect').mockReturnValue({
            height: 120,
            width: 500,
            top: 0,
            bottom: 120,
            left: 0,
            right: 500,
            x: 0,
            y: 0,
            toJSON: () => ({}),
        })
        tr2.after(detailTr)
        measurement.measure()
        expect(rectCounts.get('2')).toBe(2)
        expect(measurement.heightOf(2)).toBe(164)

        // Collapsing row 2 re-measures row 2 once so height resets back to 44
        detailTr.remove()
        measurement.measure()
        expect(rectCounts.get('2')).toBe(3)
        expect(measurement.heightOf(2)).toBe(44)
    }, 15_000)

    it('computes 150,000 numeric selection summaries (count/sum/avg/min/max) without RangeError', () => {
        const count = 150_000
        const bigRows: TableRow<{ amount: number | string | null }>[] = new Array(count)
        let expectedSum = 0
        let expectedMin = Number.POSITIVE_INFINITY
        let expectedMax = Number.NEGATIVE_INFINITY
        for (let i = 0; i < count; i++) {
            const val = ((i % 997) - 250) * 1.5
            bigRows[i] = createTableRow({ _key: `k_${i}`, cells: { amount: val } })
            expectedSum += val
            if (val < expectedMin) expectedMin = val
            if (val > expectedMax) expectedMax = val
        }

        const stats = computeNumericColumnStats(bigRows, 'amount')
        expect(stats).toEqual({
            numericCount: count,
            sum: expectedSum,
            avg: expectedSum / count,
            min: expectedMin,
            max: expectedMax,
        })

        // End-to-end verification through useServerTable / useTableActions.selectedTotals
        const selectionMap: RowSelectionState = {}
        for (let i = 0; i < count; i++) {
            selectionMap[`k_${i}`] = true
        }

        const payload = createTablePayload({
            schema: {
                name: 'bulk_150k',
                capabilities: {
                    row_selection: true,
                    selection_summaries: true,
                },
                selection: {
                    enabled: true,
                    select_all_matching: false,
                    summaries: ['amount'],
                    match_columns: [],
                    match_reason: null,
                },
            },
            columns: [createColumnSchema({ key: 'amount', label: 'Amount' })],
            rows: bigRows,
            summaries: {
                amount: [
                    { key: 'count', label: 'Count', value: null, scope: 'page' },
                    { key: 'sum', label: 'Sum', value: null, scope: 'page' },
                    { key: 'avg', label: 'Avg', value: null, scope: 'page' },
                    { key: 'min', label: 'Min', value: null, scope: 'page' },
                    { key: 'max', label: 'Max', value: null, scope: 'page' },
                ],
            },
        })

        const scope = trackScope(effectScope())
        let state!: ReturnType<typeof useServerTable>
        scope.run(() => {
            state = useServerTable(payload, { syncUrl: false })
        })
        state.rowSelection.value = selectionMap

        const items = state.selectedTotals.value['amount']
        expect(items).toBeDefined()
        expect(items?.map((item) => item.value)).toEqual([
            count,
            expectedSum,
            expectedSum / count,
            expectedMin,
            expectedMax,
        ])
    }, 15_000)

    it('preserves exact formatter, timezone fallback, row-lock override, TextCell highlight, timeline bucket, Kanban subtotal & O(N) grouping parity', async () => {
        // 1. Formatter caches & output parity
        const nf1 = getCachedNumberFormatter('en-US', () => ({ minimumFractionDigits: 2 }), 'en-US|n|2')
        const nf2 = getCachedNumberFormatter('en-US', () => ({ minimumFractionDigits: 2 }), 'en-US|n|2')
        expect(nf1).toBe(nf2)
        const df1 = getCachedDateFormatter('en-US', () => ({ dateStyle: 'medium', timeZone: 'UTC' }), 'en-US|d|UTC|0')
        const df2 = getCachedDateFormatter('en-US', () => ({ dateStyle: 'medium', timeZone: 'UTC' }), 'en-US|d|UTC|0')
        expect(df1).toBe(df2)

        expect(formatMoney(12345, 'USD', { locale: 'en-US', inCents: true })).toBe('$123.45')
        expect(formatNumber(1234.5, { locale: 'en-US', decimals: 2 })).toBe('1,234.50')
        expect(formatDate('2026-12-15', { locale: 'en-US', timezone: 'UTC', format: 'date' })).toBe('Dec 15, 2026')
        expect(formatDate('2026-12-15T14:30:00Z', { locale: 'en-US', timezone: 'Invalid/Zone', format: 'date' })).toBeTruthy()

        // 2. EditableDateCell invalid-timezone UTC fallback parity when editing
        const dateColumn = createColumnSchema({ key: 'due_at', label: 'Due' })
        const dateRow = createTableRow({ _key: 'd1', cells: { due_at: '2026-12-15T14:30:00Z' } })
        const DateHost = defineComponent({
            setup() {
                provideTabulaCellEnv({
                    searchTerm: computed(() => ''),
                    highlightSearch: computed(() => false),
                    locale: computed(() => 'en-US'),
                    timezone: computed(() => 'Mars/Olympus'),
                    precognitionEnabled: computed(() => false),
                    formatters: {},
                    icons: {},
                })
                return () =>
                    h(EditableDateCell, {
                        value: dateRow.cells['due_at'] as string,
                        row: dateRow,
                        column: dateColumn,
                        componentProps: { with_time: false },
                        allowedInteractions: ['update'],
                        isBusy: false,
                        error: null,
                        invoke: vi.fn(async () => ({ ok: true as const, status: 'success' as const, value: null, refresh: 'none' as const, meta: {} })),
                        validate: vi.fn(async () => true),
                    })
            },
        })
        const dateWrap = trackWrapper(mount(DateHost))
        await dateWrap.find('button').trigger('click')
        const dateInput = dateWrap.find('input[type="date"]')
        expect(dateInput.exists()).toBe(true)
        expect((dateInput.element as HTMLInputElement).value).toBe('2026-12-15')

        // 3. TextCell multi-token highlighting parity via shared SearchHighlightSpec
        const textCol = createColumnSchema({ key: 'title', label: 'Title', searchable: true })
        const textRow = createTableRow({ _key: 't1', cells: { title: 'Alpha Beta Gamma' } })
        const TextHost = defineComponent({
            setup() {
                provideTabulaCellEnv({
                    searchTerm: computed(() => 'gamma alpha'),
                    highlightSearch: computed(() => true),
                    locale: computed(() => 'en-US'),
                    timezone: computed(() => 'UTC'),
                    precognitionEnabled: computed(() => false),
                    formatters: {},
                    icons: {},
                })
                return () =>
                    h(TextCell, {
                        value: textRow.cells['title'],
                        row: textRow,
                        column: textCol,
                        componentProps: {},
                        allowedInteractions: [],
                        isBusy: false,
                        error: null,
                        invoke: vi.fn(async () => ({ ok: true as const, status: 'success' as const, value: null, refresh: 'none' as const, meta: {} })),
                        validate: vi.fn(async () => true),
                    })
            },
        })
        const textWrap = trackWrapper(mount(TextHost))
        expect(textWrap.findAll('mark').map((m) => m.text())).toEqual(['Alpha', 'Gamma'])

        // 4. useRowLocking O(1) lock lookup & localLockOverrides precedence
        const lockTransport = createMockTransport()
        lockTransport.enqueueSetResponse({
            ok: false,
            locked_by: { user_id: 'other', name: 'Other User', expires_at: '2026-01-01T00:05:00Z' },
        })
        lockTransport.enqueueSetResponse({
            ok: true,
            locked_by: { user_id: 'me', name: 'Me', expires_at: '2026-01-01T00:05:00Z' },
        })
        lockTransport.enqueueSetResponse({ ok: true })

        const lockRows = ref([
            createTableRow({
                _key: 'row_locked_server',
                cells: { name: 'Locked By Server' },
                _locked_by: { user_id: 'other', name: 'Server Lock', expires_at: '2026-01-01T00:05:00Z' },
            }),
            createTableRow({
                _key: 'row_contested',
                cells: { name: 'Contested Row' },
                _locked_by: null,
            }),
        ])
        const lockedPayload = createTablePayload({
            schema: {
                name: 'lock_override_perf',
                lock_config: { ttl_seconds: 60, heartbeat_seconds: 20, block_other_editors: true },
            },
            endpoints: { set: '/tables/lock/set' },
            rows: lockRows.value,
        })
        const lockScope = trackScope(effectScope())
        let locking!: ReturnType<typeof useRowLocking<{ name: string }>>
        lockScope.run(() => {
            locking = useRowLocking({
                schema: computed(() => lockedPayload.schema),
                endpoints: computed(() => lockedPayload.endpoints),
                rows: computed(() => lockRows.value),
                transport: lockTransport,
            })
        })
        expect(locking.isRowLockedByOther(lockRows.value[0]!)).toBe(true)
        expect(locking.getRowLock('row_locked_server')?.name).toBe('Server Lock')
        expect(locking.isRowLockedByOther(lockRows.value[1]!)).toBe(false)

        // Acquire fails -> localLockOverrides marks row_contested locked despite row._locked_by === null
        expect(await locking.acquireRowLock('row_contested')).toBe(false)
        expect(locking.getRowLock('row_contested')?.name).toBe('Other User')
        expect(locking.isRowLockedByOther(lockRows.value[1]!)).toBe(true)

        // Next acquire succeeds -> removes override and marks row owned by self (not locked by other)
        expect(await locking.acquireRowLock('row_contested')).toBe(true)
        expect(locking.getRowLock('row_contested')).toBeNull()
        expect(locking.isRowLockedByOther(lockRows.value[1]!)).toBe(false)
        await locking.releaseRowLock('row_contested', false)

        // 5. O(N) Server Grouping precedence & prefix boundaries in TableGrid
        const expRow = createTableRow({ _key: 'exp_row', cells: { status: 'late', created_at: '2024-01-01' } })
        const groupCols = [
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'created_at', label: 'Created' }),
        ]
        const groupRows = [
            expRow,
            createTableRow({ _key: 'meta_row', cells: { status: 'ignored', created_at: '2027-08-15' }, meta: { _group_key: '2026' } }),
            createTableRow({ _key: 'prefix_2027', cells: { status: 'open', created_at: '2027-08-20T09:00:00Z' } }),
            createTableRow({ _key: 'precedence_row', cells: { status: 'open', created_at: '2026-05-01' } }),
            createTableRow({ _key: 'null_row', cells: { status: 'open', created_at: null } }),
            createTableRow({ _key: 'exact_row', cells: { status: 'open', created_at: 'exact_key' } }),
            createTableRow({ _key: 'prefix_false', cells: { status: 'other', created_at: '20260511' } }),
            createTableRow({ _key: 'ungrouped_1', cells: { status: 'open', created_at: '2024-02-01' } }),
            createTableRow({ _key: 'ungrouped_2', cells: { status: 'open', created_at: '2024-02-02' } }),
        ]
        const groups: TableGroupItem[] = [
            { key: '2026', label: 'Year 2026', count: 3, rows: [expRow] },
            { key: '2026-05', label: 'May 2026', count: 1 },
            { key: '2027-08', label: 'Aug 2027', count: 1 },
            { key: '__null__', label: 'No Date', count: 1 },
            { key: 'exact_key', label: 'Exact Bucket', count: 1 },
        ]
        const groupedPayload = createTablePayload({
            schema: { name: 'grouped_parity' },
            columns: groupCols,
            rows: groupRows,
            groups,
            state: { group_by: 'created_at' },
        })

        const groupWrap = trackWrapper(
            mount(DataTable, {
                props: { initial: groupedPayload, transport: createMockTransport(), options: { syncUrl: false } },
            }),
        )
        await flushPromises()
        await nextTick()

        const getBodyOrder = () =>
            groupWrap
                .findAll('tbody tr')
                .map((tr) => tr.attributes('data-tabula-group-header') ?? tr.attributes('data-tabula-row'))
                .filter((v): v is string => Boolean(v))

        // Verify exact group headers, first-group precedence (precedence_row hits '2026' before '2026-05'),
        // date boundary check ('20260511' is NOT grouped into '2026'), and leftover order!
        expect(getBodyOrder()).toEqual([
            '2026',
            'exp_row',
            'meta_row',
            'precedence_row',
            '2026-05',
            '2027-08',
            'prefix_2027',
            '__null__',
            'null_row',
            'exact_key',
            'exact_row',
            'prefix_false',
            'ungrouped_1',
            'ungrouped_2',
        ])

        // Collapsing a group omits its rows cleanly
        await groupWrap.find('[data-tabula-group-toggle="exact_key"]').trigger('click')
        expect(getBodyOrder()).toEqual([
            '2026',
            'exp_row',
            'meta_row',
            'precedence_row',
            '2026-05',
            '2027-08',
            'prefix_2027',
            '__null__',
            'null_row',
            'exact_key',
            'prefix_false',
            'ungrouped_1',
            'ungrouped_2',
        ])

        // 6. Kanban & Timeline view parity (memoized subtotals on dragover + chronological timeline bucket labels)
        const boardPayload = createTablePayload({
            schema: {
                name: 'kanban_timeline_parity',
                view_modes: [
                    {
                        key: 'kanban',
                        label: 'Kanban',
                        icon: 'columns',
                        component: 'tabula:view-kanban',
                        default: true,
                        props: {
                            group_by: 'status',
                            title_column: 'title',
                            subtotal_column: 'amount',
                            columns: [
                                { key: 'todo', label: 'To Do' },
                                { key: 'done', label: 'Done' },
                            ],
                        },
                    },
                    {
                        key: 'timeline',
                        label: 'Timeline',
                        icon: 'clock',
                        component: 'tabula:view-timeline',
                        default: false,
                        props: {
                            date_column: 'scheduled_at',
                            title_column: 'title',
                            group_bucket: 'month',
                        },
                    },
                ],
            },
            columns: [
                createColumnSchema({ key: 'status', label: 'Status' }),
                createColumnSchema({ key: 'title', label: 'Title' }),
                createColumnSchema({
                    key: 'amount',
                    label: 'Amount',
                    component: { name: 'tabula:money', props: { currency: 'USD', in_minor_units: true }, interactions: [] },
                }),
                createColumnSchema({ key: 'scheduled_at', label: 'Scheduled' }),
            ],
            rows: [
                createTableRow({ _key: 'b1', cells: { status: 'todo', title: 'Task 1', amount: 1500, scheduled_at: '2026-12-05T10:00:00Z' } }),
                createTableRow({ _key: 'b2', cells: { status: 'todo', title: 'Task 2', amount: 2500, scheduled_at: '2026-11-20T10:00:00Z' } }),
                createTableRow({ _key: 'b3', cells: { status: 'done', title: 'Task 3', amount: 4000, scheduled_at: null } }),
            ],
            state: { mode: 'kanban' },
        })

        const viewWrap = trackWrapper(
            mount(DataTable, {
                props: { initial: boardPayload, transport: createMockTransport(), options: { syncUrl: false } },
            }),
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(viewWrap.find('[data-tabula-kanban-column="todo"]').text()).toContain('$40.00')
        expect(viewWrap.find('[data-tabula-kanban-column="done"]').text()).toContain('$40.00')
        await viewWrap.find('[data-tabula-kanban-column="done"]').trigger('dragover')
        expect(viewWrap.find('[data-tabula-kanban-column="done"]').text()).toContain('$40.00')

        await viewWrap.find('[data-tabula-view-mode="timeline"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const bucketEls = viewWrap.findAll('[data-tabula-timeline-bucket]')
        expect(bucketEls.map((el) => el.attributes('data-tabula-timeline-bucket'))).toEqual([
            '2026-11',
            '2026-12',
            'undated',
        ])
        expect(bucketEls[0]!.text()).toContain('2026')
        expect(bucketEls[2]!.text()).toContain('Undated')

        // 7. Server-driven _pinned rows on refresh/pagination pin even when capabilities.row_pinning === false
        const pinBase = createTablePayload({
            schema: {
                name: 'server_pin_refresh_parity',
                capabilities: { row_pinning: false },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [
                createTableRow({ _key: 'p1', cells: { name: 'Normal' } }),
                createTableRow({ _key: 'p2', cells: { name: 'Also Normal' } }),
            ],
            meta: { mode: 'offset', current_page: 1, per_page: 2, from: 1, to: 2, total: 4, last_page: 2 },
        })
        const pinTransport = createMockTransport()
        pinTransport.setGetHandler(({ state }) => ({
            ...createTablePayload({
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({ _key: 'p3', cells: { name: 'Page 2 Normal' } }),
                    createTableRow({ _key: 'p4', cells: { name: 'Page 2 Pinned' }, _pinned: 'top' }),
                ],
                state,
                meta: {
                    mode: 'offset',
                    current_page: state.page,
                    per_page: 2,
                    from: 3,
                    to: 4,
                    total: 4,
                    last_page: 2,
                },
            }),
            schema: null,
        }))
        const pinScope = trackScope(effectScope())
        let pinState!: ReturnType<typeof useServerTable>
        pinScope.run(() => {
            pinState = useServerTable(pinBase, { transport: pinTransport, syncUrl: false })
        })
        expect(pinState.rowPinning.value).toEqual({ top: [], bottom: [] })
        pinState.setPage(2)
        await flushPromises()
        expect(pinState.rowPinning.value).toEqual({ top: ['p4'], bottom: [] })
        expect(pinState.pinnedRowCache.value['p4']?._key).toBe('p4')
    }, 15_000)
})

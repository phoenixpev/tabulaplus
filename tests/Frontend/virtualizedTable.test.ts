import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, ref, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGrid from '../../resources/js/components/TableGrid.vue'
import TablePagination from '../../resources/js/components/TablePagination.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import { createTanStackQueryTransport } from '../../resources/js/transports/tanstackQueryTransport'
import { buildFlatQueryParams, insertRowIntoPayload } from '../../resources/js/transports/types'
import {
    computeScaledWheelStep,
    computeScrollTopForRow,
    computeVirtualLayout,
    computeVirtualMetrics,
    computeVirtualScrollScale,
    DEFAULT_VIRTUAL_OVERSCAN,
    MAX_VIRTUAL_SCROLL_HEIGHT,
    normalizeWheelDeltaY,
    VIRTUAL_ROW_HEIGHT_BY_DENSITY,
    WHEEL_LINE_HEIGHT_PX,
    type VirtualAnchor,
} from '../../resources/js/utils/virtualScroll'
import { useVirtualMeasurement } from '../../resources/js/composables/useVirtualMeasurement'
import type { ActionSchema, ColumnComponentInteractionSchema } from '../../resources/js/types/schema'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type { TableRefreshPayload, TableRow } from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

const TOTAL_MILLION_ROWS = 1_050_012

function makeRowsSlice(start: number, count: number): TableRow<{ id: number; name: string }>[] {
    return Array.from({ length: count }, (_, idx) => {
        const rowNum = start + idx + 1
        return createTableRow({
            _key: `row-${rowNum}`,
            cells: {
                id: rowNum,
                name: `User ${rowNum}`,
            },
        })
    })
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

function makeEditAction(): Extract<ActionSchema, { type: 'function' }> {
    return {
        key: 'mark_reviewed',
        label: 'Mark Reviewed',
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

async function waitForRaf(): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve, 35))
    await flushPromises()
    await nextTick()
}

describe('Row Virtualization and Chunked Range Loading', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        localStorage.clear()
        sessionStorage.clear()
        document.body.innerHTML = ''
        mockRouter.get.mockReset()
        mockRouter.reload.mockReset()
        mockRouter.prefetch.mockReset()
        mockRouter.visit.mockReset()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('keeps reported rows physically inside the viewport for every scrollTop in scaled mode', () => {
        const total = 1_050_012
        const rowHeight = 44
        const viewportHeight = 600
        const maxScroll = MAX_VIRTUAL_SCROLL_HEIGHT - viewportHeight

        const assertAnchored = (scrollTop: number): void => {
            const m = computeVirtualMetrics({ total, rowHeight, viewportHeight, scrollTop })
            expect(m.topSpacerHeight + (m.renderEnd - m.renderStart) * rowHeight + m.bottomSpacerHeight)
                .toBe(m.physicalHeight)
            const rowTop = (index: number): number =>
                m.topSpacerHeight + (index - m.renderStart) * rowHeight
            // First reported-visible row must intersect the viewport and the rendered rows must cover it.
            expect(rowTop(m.visibleStart) + rowHeight).toBeGreaterThan(scrollTop)
            expect(rowTop(m.visibleStart)).toBeLessThanOrEqual(scrollTop + viewportHeight)
            expect(rowTop(m.renderStart)).toBeLessThanOrEqual(Math.max(scrollTop, 0))
            expect(rowTop(m.renderEnd)).toBeGreaterThanOrEqual(
                Math.min(scrollTop + viewportHeight, m.physicalHeight) - 1,
            )
            expect(m.renderStart).toBeLessThanOrEqual(m.visibleStart)
            expect(m.renderEnd).toBeGreaterThanOrEqual(m.visibleEnd)
        }

        for (let s = 0; s <= 1_000; s++) {
            assertAnchored(s)
            assertAnchored(maxScroll - s)
        }
        for (let s = 0; s <= maxScroll; s += 12_345.6) {
            assertAnchored(s)
        }

        for (const index of [0, 1, total - 22, total - 2, total - 1]) {
            const scrollTop = computeScrollTopForRow({ index, total, rowHeight, viewportHeight })
            const m = computeVirtualMetrics({ total, rowHeight, viewportHeight, scrollTop })
            expect(m.renderStart).toBeLessThanOrEqual(index)
            expect(m.renderEnd).toBeGreaterThan(index)
            const top = m.topSpacerHeight + (index - m.renderStart) * rowHeight
            expect(top).toBeGreaterThanOrEqual(scrollTop - 1)
            expect(top + rowHeight).toBeLessThanOrEqual(scrollTop + viewportHeight + 1)
        }
    })

    it('computes scaled scroll metrics accurately for 1,050,012 rows and preserves unscaled math for small tables', () => {
        expect(MAX_VIRTUAL_SCROLL_HEIGHT).toBe(10_000_000)
        expect(DEFAULT_VIRTUAL_OVERSCAN).toBe(10)
        expect(VIRTUAL_ROW_HEIGHT_BY_DENSITY).toEqual({
            compact: 36,
            comfortable: 44,
            spacious: 56,
        })

        // Unscaled table (100 rows x 44px = 4,400px <= 10M)
        const unscaledMid = computeVirtualMetrics({
            total: 100,
            rowHeight: 44,
            viewportHeight: 440,
            scrollTop: 880,
            overscan: 10,
        })
        expect(unscaledMid.physicalHeight).toBe(4400)
        expect(unscaledMid.visibleStart).toBe(20)
        expect(unscaledMid.visibleEnd).toBe(30)
        expect(unscaledMid.renderStart).toBe(10)
        expect(unscaledMid.renderEnd).toBe(40)
        expect(unscaledMid.topSpacerHeight).toBe(440)
        expect(unscaledMid.bottomSpacerHeight).toBe(2640)

        // Scaled table: 1,050,012 rows x 44px = 46,200,528px -> capped at 10,000,000px
        const viewportHeight = 600
        const rowHeight = 44
        const topMetrics = computeVirtualMetrics({
            total: TOTAL_MILLION_ROWS,
            rowHeight,
            viewportHeight,
            scrollTop: 0,
        })
        expect(topMetrics.totalLogicalHeight).toBe(TOTAL_MILLION_ROWS * rowHeight)
        expect(topMetrics.physicalHeight).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)
        expect(topMetrics.visibleStart).toBe(0)
        expect(topMetrics.renderStart).toBe(0)
        expect(topMetrics.topSpacerHeight).toBe(0)
        expect(
            topMetrics.topSpacerHeight +
                (topMetrics.renderEnd - topMetrics.renderStart) * rowHeight +
                topMetrics.bottomSpacerHeight,
        ).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)

        // Bottom scroll maps directly to the last row (index TOTAL_MILLION_ROWS - 1)
        const bottomScrollTop = computeScrollTopForRow({
            index: TOTAL_MILLION_ROWS - 1,
            total: TOTAL_MILLION_ROWS,
            rowHeight,
            viewportHeight,
        })
        expect(bottomScrollTop).toBe(MAX_VIRTUAL_SCROLL_HEIGHT - viewportHeight)

        const bottomMetrics = computeVirtualMetrics({
            total: TOTAL_MILLION_ROWS,
            rowHeight,
            viewportHeight,
            scrollTop: bottomScrollTop,
        })
        expect(bottomMetrics.visibleEnd).toBe(TOTAL_MILLION_ROWS)
        expect(bottomMetrics.renderEnd).toBe(TOTAL_MILLION_ROWS)
        expect(bottomMetrics.bottomSpacerHeight).toBe(0)
        expect(
            bottomMetrics.topSpacerHeight +
                (bottomMetrics.renderEnd - bottomMetrics.renderStart) * rowHeight +
                bottomMetrics.bottomSpacerHeight,
        ).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)

        // Middle target row round-trips cleanly
        const midRowTop = computeScrollTopForRow({
            index: 450_200,
            total: TOTAL_MILLION_ROWS,
            rowHeight,
            viewportHeight,
        })
        const midMetrics = computeVirtualMetrics({
            total: TOTAL_MILLION_ROWS,
            rowHeight,
            viewportHeight,
            scrollTop: midRowTop,
        })
        expect(midMetrics.visibleStart).toBe(450_200)
        expect(
            midMetrics.topSpacerHeight +
                (midMetrics.renderEnd - midMetrics.renderStart) * rowHeight +
                midMetrics.bottomSpacerHeight,
        ).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)
    })

    it('builds virtualized payloads, range query params, and insertRow meta cleanly without altering non-virtualized none mode', () => {
        const nonVirtualized = createTablePayload({
            schema: { pagination_mode: 'none' },
            rows: makeRowsSlice(0, 3),
        })
        expect(nonVirtualized.schema.virtualization).toEqual({
            enabled: false,
            chunk_size: 200,
            row_height: null,
        })
        expect(nonVirtualized.schema.max_height).toBeNull()
        expect(nonVirtualized.meta).not.toHaveProperty('virtual')

        const virtualized = createTablePayload({
            schema: { virtualization: { enabled: true, chunk_size: 200 } },
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })
        expect(virtualized.schema.pagination_mode).toBe('none')
        expect(virtualized.schema.max_height).toBe('600px')
        expect(virtualized.schema.virtualization).toEqual({
            enabled: true,
            chunk_size: 200,
            row_height: null,
        })
        expect(virtualized.meta).toMatchObject({
            mode: 'none',
            per_page: 200,
            total: TOTAL_MILLION_ROWS,
            from: 1,
            to: 200,
            has_more: true,
            has_previous: false,
            virtual: {
                offset: 0,
                limit: 200,
                total: TOTAL_MILLION_ROWS,
            },
        })

        const params = buildFlatQueryParams(virtualized.state, ['rows'], {
            paginationMode: 'none',
            rangeOffset: 400,
            rangeLimit: 200,
        })
        expect(params.get('range_offset')).toBe('400')
        expect(params.get('range_limit')).toBe('200')
        expect(params.getAll('include[]')).toEqual(['rows'])
        expect(params.has('page')).toBe(false)
        expect(params.has('per_page')).toBe(false)

        const inserted = insertRowIntoPayload(
            virtualized,
            createTableRow({ _key: 'new-row', cells: { id: 9999999, name: 'New' } }),
        )
        expect(inserted.meta.mode).toBe('none')
        if (inserted.meta.mode === 'none') {
            expect(inserted.meta.total).toBe(TOTAL_MILLION_ROWS + 1)
            expect(inserted.meta.per_page).toBe(200)
            expect(inserted.meta.virtual?.total).toBe(TOTAL_MILLION_ROWS + 1)
        }
    })

    it('renders only visible + overscan rows in DOM with fixed height, scaled spacers, and virtual position indicator for 1,050,012 rows', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'million_users',
                locale: 'en-US',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                max_height: null,
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // Default maxHeight '600px' is enforced on scroll container
        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        expect(scrollContainer.exists()).toBe(true)
        expect(scrollContainer.attributes('data-tabula-max-height')).toBe('600px')
        expect((scrollContainer.element as HTMLElement).style.maxHeight).toBe('600px')

        // Viewport 600px / 44px = 14 visible rows + 10 overscan below = 24 rendered rows
        const renderedRows = wrapper.findAll('tr[data-tabula-row]')
        expect(renderedRows.length).toBeLessThan(40)
        expect(renderedRows).toHaveLength(24)
        expect((renderedRows[0]!.element as HTMLElement).style.height).toBe('')
        expect(renderedRows[0]!.attributes('data-tabula-virtual-index')).toBe('0')

        const topSpacer = wrapper.find('[data-tabula-virtual-spacer="top"]')
        const bottomSpacer = wrapper.find('[data-tabula-virtual-spacer="bottom"]')
        expect(topSpacer.exists()).toBe(true)
        expect(bottomSpacer.exists()).toBe(true)
        expect((topSpacer.element as HTMLElement).style.height).toBe('0px')
        const bottomHeight = Number.parseInt(
            (bottomSpacer.element as HTMLElement).style.height,
            10,
        )
        expect(bottomHeight + 24 * 44).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)

        // Pagination shows both total count and virtual window position
        const pagination = wrapper.find('[data-tabula-pagination]')
        expect(pagination.text()).toContain('Showing all 1,050,012 results')
        const virtualPos = pagination.find('[data-tabula-virtual-position]')
        expect(virtualPos.exists()).toBe(true)
        expect(virtualPos.text()).toBe('Rows 1–14 of 1,050,012')

        // Respects density row height fallbacks when row_height is null without forcing tr inline height
        wrapper.unmount()

        for (const [density, expectedPx] of Object.entries(VIRTUAL_ROW_HEIGHT_BY_DENSITY)) {
            const densityPayload = createTablePayload({
                schema: {
                    name: `density_${density}`,
                    default_density: density as 'compact' | 'comfortable' | 'spacious',
                    virtualization: { enabled: true, chunk_size: 200, row_height: null },
                },
                rows: makeRowsSlice(0, 200),
                meta: { total: 500 },
            })
            const dWrapper = mount(DataTable, {
                props: { initial: densityPayload, transport: createMockTransport(), options: { syncUrl: false } },
            })
            await flushPromises()
            const firstRow = dWrapper.find('tr[data-tabula-row]')
            expect((firstRow.element as HTMLElement).style.height).toBe('')
            const expectedVisible = Math.min(500, Math.ceil(600 / expectedPx))
            expect(dWrapper.find('[data-tabula-virtual-position]').text()).toBe(
                `Rows 1–${expectedVisible} of 500`,
            )
            const dRows = dWrapper.findAll('tr[data-tabula-row]')
            const dBottom = Number.parseInt(
                (dWrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style.height,
                10,
            )
            expect(dBottom + dRows.length * expectedPx).toBe(500 * expectedPx)
            dWrapper.unmount()
        }

        // Direct TablePagination position check
        const customPosPagination = mount(TablePagination, {
            props: {
                schema: payload.schema,
                perPage: 200,
                meta: payload.meta,
                virtualWindow: { start: 450_200, end: 450_230, total: TOTAL_MILLION_ROWS },
            },
        })
        expect(customPosPagination.find('[data-tabula-virtual-position]').text()).toBe(
            'Rows 450,201–450,230 of 1,050,012',
        )
        customPosPagination.unmount()
    })

    it('fetches chunks on rAF-throttled scroll, maps bottom scroll to last row, renders skeletons for unloaded ranges, deduplicates, and aborts out-of-range flings', async () => {
        const transport = createMockTransport()
        const deferredByOffset = new Map<number, ReturnType<typeof createDeferred<TableRefreshPayload>>>()

        const basePayload = createTablePayload({
            schema: {
                name: 'scroll_virtual',
                locale: 'en-US',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                capabilities: { row_selection: true, column_pinning: true },
                row_actions: [makeEditAction()],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', width: '80px', pinnable: true, default_pin: 'left' }),
                createColumnSchema({ key: 'name', label: 'Name', width: '200px' }),
            ],
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })

        transport.setGetHandler((call) => {
            const offset = call.rangeOffset ?? 0
            const deferred = createDeferred<TableRefreshPayload>()
            deferredByOffset.set(offset, deferred)
            return deferred.promise
        })

        const wrapper = mount(DataTable, {
            props: { initial: basePayload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement

        // 1) Rapid multiple scroll events coalesce into a single rAF fetch for chunk 1 (offset 200)
        // Row 205 -> logicalTop = 205 * 44 = 9020 -> scrollTop scaled
        const row205Top = computeScrollTopForRow({
            index: 205,
            total: TOTAL_MILLION_ROWS,
            rowHeight: 44,
            viewportHeight: 600,
        })
        scrollEl.scrollTop = row205Top - 44
        await scrollContainer.trigger('scroll')
        scrollEl.scrollTop = row205Top
        await scrollContainer.trigger('scroll')
        await waitForRaf()

        // Only 1 request for chunk 1 (offset 200, limit 200)
        const offset200Calls = transport.getCalls.filter((c) => c.rangeOffset === 200)
        expect(offset200Calls).toHaveLength(1)
        expect(offset200Calls[0]?.rangeLimit).toBe(200)
        expect(offset200Calls[0]?.include).toEqual(['rows'])
        expect(offset200Calls[0]?.url).toContain('range_offset=200')
        expect(offset200Calls[0]?.url).toContain('range_limit=200')
        expect(offset200Calls[0]?.url).toContain('include%5B%5D=rows')

        // While chunk 1 is still loading, unloaded slots render fixed-height skeletons with pinned columns & selection, never empty state
        expect(wrapper.text()).not.toContain('No records found')
        const skRows = wrapper.findAll('tr[data-tabula-virtual-skeleton]')
        expect(skRows.length).toBeGreaterThan(0)
        expect(skRows[0]!.attributes('aria-hidden')).toBe('true')
        expect((skRows[0]!.element as HTMLElement).style.height).toBe('44px')
        const skTds = skRows[0]!.findAll('td')
        expect(skTds).toHaveLength(4)
        expect((skTds[0]!.element as HTMLElement).style.insetInlineStart).toBe('0px')
        expect(skTds[1]!.attributes('data-tabula-pin-edge')).toBe('start')
        expect((skTds[1]!.element as HTMLElement).style.insetInlineStart).toBe('40px')

        // Trigger another scroll within the same unloaded chunk -> deduplicated (no duplicate fetch)
        scrollEl.scrollTop = row205Top + 20
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(transport.getCalls.filter((c) => c.rangeOffset === 200)).toHaveLength(1)

        // 2) Fling to the very bottom (last row index TOTAL_MILLION_ROWS - 1) while chunk 1 is still pending!
        const bottomScrollTop = computeScrollTopForRow({
            index: TOTAL_MILLION_ROWS - 1,
            total: TOTAL_MILLION_ROWS,
            rowHeight: 44,
            viewportHeight: 600,
        })
        scrollEl.scrollTop = bottomScrollTop
        await scrollContainer.trigger('scroll')
        await waitForRaf()

        // Chunk 1's AbortSignal must be aborted on fling!
        expect(offset200Calls[0]?.signal?.aborted).toBe(true)

        // Last chunk (Math.floor((1_050_012 - 1) / 200) = 5250 -> offset 1,050,000) is requested!
        const lastChunkOffset = Math.floor((TOTAL_MILLION_ROWS - 1) / 200) * 200
        expect(lastChunkOffset).toBe(1_050_000)
        const lastChunkCall = transport.getCalls.find((c) => c.rangeOffset === lastChunkOffset)
        expect(lastChunkCall).toBeDefined()

        // Resolve last chunk -> last row (id 1,050,012) is rendered in DOM!
        const lastChunkDeferred = deferredByOffset.get(lastChunkOffset)
        expect(lastChunkDeferred).toBeDefined()
        lastChunkDeferred!.resolve({
            ...basePayload,
            schema: null,
            data: makeRowsSlice(lastChunkOffset, 12),
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: 200,
                total: TOTAL_MILLION_ROWS,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: lastChunkOffset + 1,
                to: TOTAL_MILLION_ROWS,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: true,
                virtual: {
                    offset: lastChunkOffset,
                    limit: 200,
                    total: TOTAL_MILLION_ROWS,
                },
            },
        })
        await flushPromises()
        await nextTick()

        const lastRowEl = wrapper.find(`tr[data-tabula-row="row-${TOTAL_MILLION_ROWS}"]`)
        expect(lastRowEl.exists()).toBe(true)
        expect(lastRowEl.attributes('data-tabula-virtual-index')).toBe(
            String(TOTAL_MILLION_ROWS - 1),
        )
        expect(wrapper.find('[data-tabula-virtual-spacer="bottom"]').attributes('style')).toContain(
            'height: 0px',
        )

        // Pinned columns + selection + row actions work on rendered virtualized rows
        expect(lastRowEl.find('[data-tabula-select-cell] input[type="checkbox"]').exists()).toBe(true)
        expect(lastRowEl.find('[data-tabula-cell="id"]').attributes('data-tabula-pin-edge')).toBe('start')
        expect(lastRowEl.find('[data-tabula-action="mark_reviewed"]').exists()).toBe(true)

        // Selection persists across scrolling away and back
        const lastCheckbox = lastRowEl.find('[data-tabula-select-cell] input[type="checkbox"]')
        await lastCheckbox.setValue(true)
        await nextTick()
        expect((lastCheckbox.element as HTMLInputElement).checked).toBe(true)

        scrollEl.scrollTop = 0
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(wrapper.find('tr[data-tabula-row="row-1"]').exists()).toBe(true)

        scrollEl.scrollTop = bottomScrollTop
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        const revisitedCheckbox = wrapper.find(
            `tr[data-tabula-row="row-${TOTAL_MILLION_ROWS}"] [data-tabula-select-cell] input[type="checkbox"]`,
        )
        expect((revisitedCheckbox.element as HTMLInputElement).checked).toBe(true)

        wrapper.unmount()
    })

    it('caps chunk cache at 60 chunks with LRU eviction, resets on filter/search/sort/tab/refresh/initialSource, and patches rows in place', async () => {
        const transport = createMockTransport()
        transport.setGetHandler((call) => {
            const offset = call.rangeOffset ?? 0
            const limit = call.rangeLimit ?? 200
            const count = Math.min(limit, Math.max(0, 100_000 - offset))
            return {
                ...initialPayload,
                schema: null,
                data: makeRowsSlice(offset, count),
                meta: {
                    mode: 'none',
                    current_page: 1,
                    per_page: 200,
                    total: 100_000,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    from: offset + 1,
                    to: offset + count,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: offset + count < 100_000,
                    has_previous: offset > 0,
                    virtual: {
                        offset,
                        limit: 200,
                        total: 100_000,
                    },
                },
            }
        })

        const initialPayload = createTablePayload({
            schema: {
                name: 'lru_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                capabilities: {
                    search: true,
                    row_selection: true,
                    component_interactions: true,
                    keyboard_navigation: true,
                },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'active', label: 'Active', badge_tone: 'success', defaults: null },
                ],
                row_actions: [makeEditAction()],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({
                    key: 'name',
                    label: 'Name',
                    sortable: true,
                    searchable: true,
                    component: {
                        name: 'tabula:text',
                        props: {},
                        interactions: [{ name: 'rename' } satisfies ColumnComponentInteractionSchema],
                    },
                }),
            ],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'active', label: 'Active' }],
                }),
            ],
            rows: makeRowsSlice(0, 200),
            meta: { total: 100_000 },
        })

        const initialRef = ref(initialPayload)
        const { table } = createScopedTable(() => initialRef.value, {
            transport,
            syncUrl: false,
        })

        expect(table.virtualChunkStats.value).toEqual({
            loadedChunks: 1,
            inflight: 0,
            cachedRows: 200,
        })

        // Scroll through 65 distinct chunks -> LRU caps at 60 chunks
        for (let c = 1; c <= 65; c++) {
            table.scrollToRow(c * 200 + 5)
            await flushPromises()
        }
        expect(table.virtualChunkStats.value.loadedChunks).toBe(60)
        expect(table.virtualChunkStats.value.cachedRows).toBe(60 * 200)

        // Inline interaction patches row in chunk 65 in place without clearing cache
        const targetRowKey = 'row-13001' // index 13000 (chunk 65)
        const patchedRow = createTableRow({
            _key: targetRowKey,
            cells: { id: 13001, name: 'Renamed User 13001' },
        })
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: patchedRow,
            meta: {},
        })
        await table.invokeCellInteraction(targetRowKey, 'name', 'rename', { value: 'Renamed User 13001' })
        expect(table.rows.value.find((r) => r._key === targetRowKey)?.cells['name']).toBe(
            'Renamed User 13001',
        )
        expect(table.virtualChunkStats.value.loadedChunks).toBe(60)

        // Keyboard navigation moves through loaded rows and scrolls window across bounds
        table.setFocusedRow('row-13006')
        for (let i = 0; i < 20; i++) {
            table.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowDown' }))
        }
        expect(table.virtualWindow.value.start).toBeGreaterThan(65 * 200)
        table.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowUp' }))
        expect(table.focusedRowKey.value).toBeTruthy()

        // Scroll then retry() resets chunk cache & window back to 0
        table.scrollToRow(405)
        await flushPromises()
        expect(table.virtualWindow.value.start).toBe(405)
        await table.retry()
        await flushPromises()
        expect(table.virtualWindow.value).toEqual({ start: 0, end: 14, total: 100_000 })
        expect(table.virtualChunkStats.value).toEqual({
            loadedChunks: 1,
            inflight: 0,
            cachedRows: 200,
        })

        // Filter change resets chunk cache, resets scroll/window to 0, and reloads chunk 0 with new total
        transport.setGetHandler(() => ({
            ...initialPayload,
            schema: null,
            data: makeRowsSlice(0, 5),
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: 200,
                total: 5,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: 1,
                to: 5,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: false,
                virtual: { offset: 0, limit: 200, total: 5 },
            },
        }))
        table.setFilter('status', 'active')
        await flushPromises()

        expect(table.virtualWindow.value).toEqual({ start: 0, end: 5, total: 5 })
        expect(table.virtualChunkStats.value).toEqual({
            loadedChunks: 1,
            inflight: 0,
            cachedRows: 5,
        })

        // Reactive initialSource replacement also resets cache & seeds new chunk 0
        initialRef.value = createTablePayload({
            schema: initialPayload.schema,
            rows: makeRowsSlice(0, 12),
            meta: { total: 12 },
        })
        await flushPromises()
        expect(table.virtualWindow.value.total).toBe(12)
        expect(table.virtualChunkStats.value).toEqual({
            loadedChunks: 1,
            inflight: 0,
            cachedRows: 12,
        })
    })

    it('supports fetchRange across fetch, tanstack-query, and inertia transports and ignores TanStack placeholderData on filter changes', async () => {
        const basePayload = createTablePayload({
            schema: {
                name: 'transport_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                url_param_prefix: 'users',
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
            endpoints: {
                page: '/users',
                get: '/tabula/users/data',
            },
        })

        // 1) FetchTransport
        const fetchRequests: TableHttpRequest[] = []
        const fetchClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                fetchRequests.push(input)
                const res: TableRefreshPayload = {
                    ...basePayload,
                    schema: null,
                    data: makeRowsSlice(200, 200),
                }
                return { status: 200, headers: {}, data: res as TResponse }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient: fetchClient })
        const { table: fetchTable } = createScopedTable(basePayload, {
            transport: fetchTransport,
            httpClient: fetchClient,
            syncUrl: false,
        })
        fetchTable.scrollToRow(205)
        await flushPromises()
        expect(fetchRequests).toHaveLength(1)
        expect(fetchRequests[0]?.url).toContain('range_offset=200')
        expect(fetchRequests[0]?.url).toContain('range_limit=200')
        expect(fetchRequests[0]?.url).toContain('include%5B%5D=rows')
        expect(fetchRequests[0]?.headers?.['If-None-Match-Schema']).toBe(basePayload.schema_hash)
        expect(fetchTable.virtualChunkStats.value.loadedChunks).toBe(2)

        // 2) TanStackQueryTransport + isPlaceholderData guard on filter change
        const tqRequests: TableHttpRequest[] = []
        const filterDeferred = createDeferred<TableHttpResponse<TableRefreshPayload>>()
        const tqClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                tqRequests.push(input)
                if (input.url.includes('range_offset=200')) {
                    return {
                        status: 200,
                        headers: {},
                        data: { ...basePayload, schema: null, data: makeRowsSlice(200, 200) } as TResponse,
                    }
                }
                return (await filterDeferred.promise) as TableHttpResponse<TResponse>
            },
        }
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
        const tqPayload = {
            ...basePayload,
            schema: { ...basePayload.schema, transport: 'tanstack-query' as const },
        }
        const tqTransport = createTanStackQueryTransport({ httpClient: tqClient, staleTime: 60_000 })
        let tqTable!: ReturnType<typeof useServerTable>
        const TqHost = defineComponent({
            setup() {
                tqTable = useServerTable(tqPayload, {
                    transport: tqTransport,
                    httpClient: tqClient,
                    staleTime: 60_000,
                    syncUrl: false,
                })
                return () => null
            },
        })
        const tqWrapper = mount(TqHost, {
            global: { plugins: [[VueQueryPlugin, { queryClient }]] },
        })
        await flushPromises()

        tqTable.scrollToRow(205)
        await flushPromises()
        expect(tqRequests.some((r) => r.url.includes('range_offset=200'))).toBe(true)
        expect(tqTable.virtualChunkStats.value.loadedChunks).toBe(2)

        // Trigger search -> while placeholderData is true, chunk cache stays cleared (does NOT re-seed stale chunk 0!)
        tqTable.setFilter('status', 'active')
        await flushPromises()
        expect(tqTable.isPlaceholderData.value).toBe(true)
        expect(tqTable.virtualChunkStats.value.loadedChunks).toBe(0)

        filterDeferred.resolve({
            status: 200,
            headers: {},
            data: {
                ...tqPayload,
                schema: null,
                data: makeRowsSlice(0, 3),
                meta: {
                    mode: 'none',
                    current_page: 1,
                    per_page: 200,
                    total: 3,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    from: 1,
                    to: 3,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                    virtual: { offset: 0, limit: 200, total: 3 },
                },
            },
        })
        await flushPromises()
        expect(tqTable.isPlaceholderData.value).toBe(false)
        expect(tqTable.virtualChunkStats.value).toEqual({
            loadedChunks: 1,
            inflight: 0,
            cachedRows: 3,
        })
        expect(tqTable.virtualWindow.value).toEqual({ start: 0, end: 3, total: 3 })
        tqWrapper.unmount()
        queryClient.clear()

        // 3) InertiaTransport falls back to httpClient for range fetches
        const inertiaRequests: TableHttpRequest[] = []
        const inertiaClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                inertiaRequests.push(input)
                return {
                    status: 200,
                    headers: {},
                    data: { ...basePayload, schema: null, data: makeRowsSlice(200, 200) } as TResponse,
                }
            },
        }
        const inertiaPayload = {
            ...basePayload,
            schema: { ...basePayload.schema, transport: 'inertia' as const },
        }
        const inertiaTransport = createInertiaTransport({ httpClient: inertiaClient })
        const { table: inertiaTable } = createScopedTable(inertiaPayload, {
            transport: inertiaTransport,
            httpClient: inertiaClient,
            syncUrl: false,
        })
        inertiaTable.scrollToRow(205)
        await flushPromises()
        expect(inertiaRequests).toHaveLength(1)
        expect(inertiaRequests[0]?.url).toContain('range_offset=200')
        expect(inertiaRequests[0]?.url).toContain('range_limit=200')
        expect(inertiaTable.virtualChunkStats.value.loadedChunks).toBe(2)
        // Unused default client helper check
        expect(typeof createDefaultHttpClient).toBe('function')
    })

    it('resets scroll container scrollTop to 0 on filter change in DataTable', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'scroll_reset_table',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                capabilities: { search: true },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 5000 },
        })
        transport.setGetHandler((call) => {
            if (call.rangeOffset !== undefined) {
                return {
                    ...payload,
                    schema: null,
                    data: makeRowsSlice(call.rangeOffset, 200),
                }
            }
            return {
                ...payload,
                schema: null,
                data: makeRowsSlice(0, 10),
                meta: {
                    mode: 'none',
                    current_page: 1,
                    per_page: 200,
                    total: 10,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    from: 1,
                    to: 10,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                    virtual: { offset: 0, limit: 200, total: 10 },
                },
            }
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 300,
            total: 5000,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(scrollEl.scrollTop).toBeGreaterThan(0)
        expect(wrapper.find('tr[data-tabula-row="row-301"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-toolbar] input[type="search"]').setValue('alice')
        await new Promise((resolve) => setTimeout(resolve, 300))
        await flushPromises()
        await nextTick()

        expect(scrollEl.scrollTop).toBe(0)
        expect(wrapper.findAll('tr[data-tabula-row]')).toHaveLength(10)
        wrapper.unmount()
    })

    it('measures rendered virtual rows post-render without row/tbody ResizeObservers, renders empty state only when total is 0, and supports keyboard navigation + retry/sort/tab resets', async () => {
        const observedTags: string[] = []
        class MockResizeObserver implements ResizeObserver {
            constructor(_cb: ResizeObserverCallback) {}
            observe(target: Element): void {
                observedTags.push(target.tagName)
            }
            unobserve(): void {}
            disconnect(): void {}
        }
        vi.stubGlobal('ResizeObserver', MockResizeObserver)

        // 1) Empty virtualized table (total = 0) renders empty state
        const emptyPayload = createTablePayload({
            schema: {
                name: 'empty_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: null },
            },
            rows: [],
            meta: { total: 0 },
        })
        const emptyWrapper = mount(DataTable, {
            props: { initial: emptyPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        expect(emptyWrapper.text()).toContain('No records found')
        expect(emptyWrapper.find('[data-tabula-virtual-spacer]').exists()).toBe(false)
        emptyWrapper.unmount()

        // 2) Post-render measurement (52px) without row/tbody ResizeObservers + keyboard nav + sort/tab/retry resets
        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
            this: HTMLElement,
        ) {
            if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                return { height: 52, width: 600, top: 0, bottom: 52, left: 0, right: 600 } as DOMRect
            }
            return { height: 0, width: 0, top: 0, bottom: 0, left: 0, right: 0 } as DOMRect
        })
        observedTags.length = 0

        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'kbd_measured_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: null },
                capabilities: { keyboard_navigation: true, row_selection: true },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'recent', label: 'Recent', badge_tone: 'info', defaults: null },
                ],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Name', sortable: true }),
            ],
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()
        await nextTick()

        // No ResizeObserver is ever attached to virtual rows or tbody
        expect(observedTags.includes('TR')).toBe(false)
        expect(observedTags.includes('TBODY')).toBe(false)

        const firstRowEl = wrapper.find('tr[data-tabula-row="row-1"]').element as HTMLElement
        expect(firstRowEl.style.height).toBe('')
        // 600px / 52px = 12 visible rows -> Rows 1–12 of 1,000
        expect(wrapper.find('[data-tabula-virtual-position]').text()).toBe('Rows 1–12 of 1,000')
        const renderedCount = wrapper.findAll('tr[data-tabula-row]').length
        const bottomSpacer = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style.height,
            10,
        )
        expect(bottomSpacer + renderedCount * 52).toBe(1000 * 52)

        // Keyboard navigation through loaded rows scrolls virtual container when leaving window
        const sectionEl = wrapper.find('[data-tabula-table="kbd_measured_virtual"]')
        const scrollEl = wrapper.find('[data-tabula-scroll-container]').element as HTMLElement
        expect(scrollEl.scrollTop).toBe(0)

        for (let i = 0; i < 15; i++) {
            await sectionEl.trigger('keydown', { key: 'ArrowDown' })
        }
        await nextTick()
        expect(scrollEl.scrollTop).toBeGreaterThan(0)
        expect(wrapper.find('tr[data-tabula-row][data-tabula-focused="true"]').exists()).toBe(true)

        await sectionEl.trigger('keydown', { key: 'k' })
        await nextTick()
        expect(wrapper.find('tr[data-tabula-row="row-14"]').attributes('data-tabula-focused')).toBe('true')

        // Toggle sort resets scrollTop back to 0
        await wrapper.find('thead button').trigger('click')
        await flushPromises()
        expect(scrollEl.scrollTop).toBe(0)

        // Scroll again, then switch tab -> resets scrollTop back to 0
        scrollEl.scrollTop = 1000
        await wrapper.find('[data-tabula-scroll-container]').trigger('scroll')
        await waitForRaf()
        expect(scrollEl.scrollTop).toBe(1000)

        await wrapper.find('[data-tabula-tab="recent"]').trigger('click')
        await flushPromises()
        expect(scrollEl.scrollTop).toBe(0)

        wrapper.unmount()
    })

    it('does not fire spurious range_offset=0 requests during scrolled resets or re-seed stale rows when fetchTransport errors', async () => {
        const requests: TableHttpRequest[] = []
        let failNextPrimary = false
        let deferredPrimary: ReturnType<typeof createDeferred<TableHttpResponse<TableRefreshPayload>>> | null =
            null

        const basePayload = createTablePayload({
            schema: {
                name: 'no_spurious_chunk0',
                transport: 'fetch',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'recent', label: 'Recent', badge_tone: 'info', defaults: null },
                ],
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
        })

        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                if (input.url.includes('range_offset=')) {
                    const offsetMatch = /range_offset=(\d+)/.exec(input.url)
                    const offset = offsetMatch?.[1] ? Number(offsetMatch[1]) : 0
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            ...basePayload,
                            schema: null,
                            data: makeRowsSlice(offset, 200),
                        } as TResponse,
                    }
                }
                if (deferredPrimary !== null) {
                    const pending = deferredPrimary
                    deferredPrimary = null
                    return (await pending.promise) as TableHttpResponse<TResponse>
                }
                if (failNextPrimary) {
                    throw new Error('Server error 500')
                }
                const nextRows = Array.from({ length: 5 }, (_, idx) =>
                    createTableRow({
                        _key: `recent-${idx + 1}`,
                        cells: { id: idx + 1, name: `Recent ${idx + 1}` },
                    }),
                )
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ...basePayload,
                        schema: null,
                        data: nextRows,
                        state: { ...basePayload.state, tab: 'recent' },
                        meta: {
                            mode: 'none',
                            current_page: 1,
                            per_page: 200,
                            total: 5,
                            total_is_estimate: false,
                            total_capped: false,
                            last_page: 1,
                            from: 1,
                            to: 5,
                            next_cursor: null,
                            prev_cursor: null,
                            has_more: false,
                            has_previous: false,
                            virtual: { offset: 0, limit: 200, total: 5 },
                        },
                    } as TResponse,
                }
            },
        }

        const fetchTransport = createFetchTransport({ httpClient })
        const wrapper = mount(DataTable, {
            props: {
                initial: basePayload,
                transport: fetchTransport,
                options: { httpClient, syncUrl: false },
            },
        })
        await flushPromises()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 300,
            total: 1000,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(wrapper.find('tr[data-tabula-row="row-301"]').exists()).toBe(true)

        requests.length = 0
        const pendingPrimary = createDeferred<TableHttpResponse<TableRefreshPayload>>()
        deferredPrimary = pendingPrimary
        failNextPrimary = true

        // Switch tab while scrolled down -> must NOT fire range_offset=0!
        await wrapper.find('[data-tabula-tab="recent"]').trigger('click')
        await flushPromises()
        expect(scrollEl.scrollTop).toBe(0)
        expect(requests.filter((r) => r.url.includes('range_offset='))).toHaveLength(0)
        expect(requests).toHaveLength(1)

        // Fail the primary fetch -> isPlaceholderData transitions true -> false with isError: true;
        // stale chunk 0 rows must NOT be re-seeded!
        pendingPrimary.reject(new Error('Network down'))
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-tabula-error], [role="alert"]').exists() || wrapper.text().includes('Network down')).toBe(true)
        expect(wrapper.findAll('tr[data-tabula-row]')).toHaveLength(0)
        expect(requests.filter((r) => r.url.includes('range_offset='))).toHaveLength(0)

        // Retry succeeds without spurious range_offset=0 fetches
        failNextPrimary = false
        requests.length = 0
        const retryBtn = wrapper.find('[role="alert"] button')
        expect(retryBtn.exists()).toBe(true)
        await retryBtn.trigger('click')
        await flushPromises()
        await nextTick()

        expect(requests.filter((r) => r.url.includes('range_offset='))).toHaveLength(0)
        expect(wrapper.find('tr[data-tabula-row="recent-1"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('handles scrolled TanStackQueryTransport cache-hit tab switches cleanly in mounted DataTable without spurious range_offset=0 fetches', async () => {
        const tqRequests: TableHttpRequest[] = []

        const makeNamedSlice = (prefix: string, start: number, count: number) =>
            Array.from({ length: count }, (_, idx) => {
                const n = start + idx + 1
                return createTableRow({
                    _key: `${prefix}-${n}`,
                    cells: { id: n, name: `${prefix} ${n}` },
                })
            })

        const basePayload = createTablePayload({
            schema: {
                name: 'tq_mounted_cache_hit',
                transport: 'tanstack-query',
                locale: 'en-US',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'active', label: 'Active', badge_tone: 'success', defaults: null },
                ],
            },
            rows: makeNamedSlice('All', 0, 200),
            meta: { total: 1000 },
        })

        const tqClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                tqRequests.push(input)
                const isActiveTab = input.url.includes('tab=active')
                const prefix = isActiveTab ? 'Active' : 'All'
                const total = isActiveTab ? 500 : 1000
                const offsetMatch = /range_offset=(\d+)/.exec(input.url)
                const offset = offsetMatch?.[1] ? Number(offsetMatch[1]) : 0
                const data = makeNamedSlice(prefix, offset, 200)
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ...basePayload,
                        schema: null,
                        data,
                        state: {
                            ...basePayload.state,
                            tab: isActiveTab ? 'active' : 'all',
                        },
                        meta: {
                            mode: 'none',
                            current_page: 1,
                            per_page: 200,
                            total,
                            total_is_estimate: false,
                            total_capped: false,
                            last_page: 1,
                            from: offset + 1,
                            to: offset + data.length,
                            next_cursor: null,
                            prev_cursor: null,
                            has_more: offset + data.length < total,
                            has_previous: offset > 0,
                            virtual: { offset, limit: 200, total },
                        },
                    } as TResponse,
                }
            },
        }

        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
        const tqTransport = createTanStackQueryTransport({
            httpClient: tqClient,
            staleTime: 60_000,
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: basePayload,
                transport: tqTransport,
                options: {
                    httpClient: tqClient,
                    staleTime: 60_000,
                    syncUrl: false,
                },
            },
            global: { plugins: [[VueQueryPlugin, { queryClient }]] },
        })
        await flushPromises()
        expect(wrapper.find('tr[data-tabula-row="All-1"]').exists()).toBe(true)

        // Switch to 'active' tab -> fetches and caches chunk 0 for 'active'
        await wrapper.find('[data-tabula-tab="active"]').trigger('click')
        await flushPromises()
        await nextTick()
        expect(wrapper.find('tr[data-tabula-row="Active-1"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-virtual-position]').text()).toBe('Rows 1–14 of 500')

        // Scroll down on 'active' tab to row 300 -> fetches chunk 1 for 'active'
        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 300,
            total: 500,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(wrapper.find('tr[data-tabula-row="Active-301"]').exists()).toBe(true)
        expect(tqRequests.some((r) => r.url.includes('tab=active') && r.url.includes('range_offset=200'))).toBe(true)

        // Switch back to 'all' while scrolled down ('all' is a FRESH cache hit in QueryClient!)
        const countBeforeCacheHit = tqRequests.length
        await wrapper.find('[data-tabula-tab="all"]').trigger('click')
        await flushPromises()
        await nextTick()

        // Zero network requests fired on cache hit (no primary GET and no spurious range_offset=0)!
        expect(tqRequests.length).toBe(countBeforeCacheHit)
        expect(scrollEl.scrollTop).toBe(0)
        expect(wrapper.find('tr[data-tabula-row="All-1"]').exists()).toBe(true)
        expect(wrapper.find('tr[data-tabula-row="Active-1"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-virtual-position]').text()).toBe('Rows 1–14 of 1,000')

        // Subsequent scroll down on cached 'all' tab fetches chunk 1 with tab=all
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 250,
            total: 1000,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        const allRangeCalls = tqRequests
            .slice(countBeforeCacheHit)
            .filter((r) => r.url.includes('range_offset=200'))
        expect(allRangeCalls).toHaveLength(1)
        expect(allRangeCalls[0]?.url).toContain('tab=all')
        expect(wrapper.find('tr[data-tabula-row="All-251"]').exists()).toBe(true)

        wrapper.unmount()
        queryClient.clear()
    })

    it('seeds chunk 0 before resetting scroll on Inertia initialSource updates without firing range_offset=0', async () => {
        const inertiaRequests: TableHttpRequest[] = []
        const initialPayload = createTablePayload({
            schema: {
                name: 'inertia_virtual_initial_swap',
                transport: 'inertia',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'recent', label: 'Recent', badge_tone: 'info', defaults: null },
                ],
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
        })
        const inertiaClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                inertiaRequests.push(input)
                const offsetMatch = /range_offset=(\d+)/.exec(input.url)
                const offset = offsetMatch?.[1] ? Number(offsetMatch[1]) : 0
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ...initialPayload,
                        schema: null,
                        data: makeRowsSlice(offset, 200),
                    } as TResponse,
                }
            },
        }
        const inertiaTransport = createInertiaTransport({ httpClient: inertiaClient })
        const wrapper = mount(DataTable, {
            props: {
                initial: initialPayload,
                transport: inertiaTransport,
                options: { httpClient: inertiaClient, syncUrl: false },
            },
        })
        await flushPromises()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 300,
            total: 1000,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(wrapper.find('tr[data-tabula-row="row-301"]').exists()).toBe(true)

        // 1) Tab click while scrolled down triggers Inertia router.get without firing range_offset=0
        inertiaRequests.length = 0
        await wrapper.find('[data-tabula-tab="recent"]').trigger('click')
        await flushPromises()
        expect(mockRouter.get).toHaveBeenCalledTimes(1)
        expect(inertiaRequests).toHaveLength(0)
        expect(scrollEl.scrollTop).toBe(0)

        // Completing Inertia visit via initial prop update renders chunk 0 with zero range_offset=0 fetches
        const nextInitial = createTablePayload({
            schema: initialPayload.schema,
            rows: Array.from({ length: 200 }, (_, idx) =>
                createTableRow({
                    _key: `next-${idx + 1}`,
                    cells: { id: idx + 1, name: `Next ${idx + 1}` },
                }),
            ),
            meta: { total: 800 },
            state: { ...initialPayload.state, tab: 'recent' },
        })
        await wrapper.setProps({ initial: nextInitial })
        await flushPromises()
        await nextTick()

        expect(inertiaRequests).toHaveLength(0)
        expect(scrollEl.scrollTop).toBe(0)
        expect(wrapper.find('tr[data-tabula-row="next-1"]').exists()).toBe(true)

        // 2) Out-of-band initial prop replacement while scrolled down must ALSO not fire range_offset=0
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 300,
            total: 800,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        expect(inertiaRequests.some((r) => r.url.includes('range_offset=200'))).toBe(true)

        inertiaRequests.length = 0
        const outOfBandInitial = createTablePayload({
            schema: initialPayload.schema,
            rows: Array.from({ length: 200 }, (_, idx) =>
                createTableRow({
                    _key: `oob-${idx + 1}`,
                    cells: { id: idx + 1, name: `OOB ${idx + 1}` },
                }),
            ),
            meta: { total: 600 },
            state: { ...initialPayload.state, tab: 'all' },
        })
        await wrapper.setProps({ initial: outOfBandInitial })
        await flushPromises()
        await nextTick()

        expect(inertiaRequests).toHaveLength(0)
        expect(scrollEl.scrollTop).toBe(0)
        expect(wrapper.find('tr[data-tabula-row="oob-1"]').exists()).toBe(true)

        wrapper.unmount()
    })

    function rangePayload(
        base: TableRefreshPayload,
        offset: number,
        limit: number,
        total: number,
    ): TableRefreshPayload {
        const count = Math.max(0, Math.min(limit, total - offset))
        return {
            ...base,
            schema: null,
            data: makeRowsSlice(offset, count),
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: limit,
                total,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: count > 0 ? offset + 1 : null,
                to: count > 0 ? offset + count : null,
                next_cursor: null,
                prev_cursor: null,
                has_more: offset + count < total,
                has_previous: offset > 0,
                virtual: { offset, limit, total },
            },
        } as TableRefreshPayload
    }

    /** Physical y of a rendered virtual row (top spacer + position among rendered rows), or null. */
    function renderedRowTop(
        wrapper: ReturnType<typeof mount>,
        index: number,
        rowHeight = 44,
    ): number | null {
        const indices = wrapper
            .findAll('[data-tabula-virtual-index]')
            .map((el) => Number(el.attributes('data-tabula-virtual-index')))
        if (indices.length === 0) {
            return null
        }
        const first = Math.min(...indices)
        const last = Math.max(...indices)
        if (index < first || index > last) {
            return null
        }
        const topSpacer = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="top"]').element as HTMLElement).style.height,
            10,
        )
        return topSpacer + (index - first) * rowHeight
    }

    function expectRowFullyVisible(
        wrapper: ReturnType<typeof mount>,
        scrollEl: HTMLElement,
        index: number,
    ): void {
        const top = renderedRowTop(wrapper, index)
        expect(top, `row ${index} must be rendered`).not.toBeNull()
        expect(top!).toBeGreaterThanOrEqual(scrollEl.scrollTop - 1)
        expect(top! + 44).toBeLessThanOrEqual(scrollEl.scrollTop + 600 + 1)
    }

    it('scrollToRow brings first/last rows of a 1,050,012-row grid fully into the mounted viewport', async () => {
        const transport = createMockTransport()
        const basePayload = createTablePayload({
            schema: {
                name: 'scroll_to_row_visible',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })
        transport.setGetHandler((call) =>
            rangePayload(
                basePayload as unknown as TableRefreshPayload,
                call.rangeOffset ?? 0,
                call.rangeLimit ?? 200,
                TOTAL_MILLION_ROWS,
            ),
        )
        const { table } = createScopedTable(basePayload, { transport, syncUrl: false })
        const wrapper = mount(TableGrid, { props: { table } })
        await flushPromises()
        const scrollEl = wrapper.find('[data-tabula-scroll-container]').element as HTMLElement

        for (const index of [
            TOTAL_MILLION_ROWS - 22,
            0,
            1,
            TOTAL_MILLION_ROWS - 2,
            TOTAL_MILLION_ROWS - 1,
        ]) {
            table.scrollToRow(index)
            await waitForRaf()
            expectRowFullyVisible(wrapper, scrollEl, index)
            expect(wrapper.find(`tr[data-tabula-row="row-${index + 1}"]`).exists()).toBe(true)
        }

        wrapper.unmount()
    })

    it('ArrowUp from the last row keeps every focused row inside the viewport and loads its chunk before moving focus', async () => {
        const transport = createMockTransport()
        const basePayload = createTablePayload({
            schema: {
                name: 'arrow_up_from_end',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                capabilities: { keyboard_navigation: true },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })
        const deferredByOffset = new Map<number, ReturnType<typeof createDeferred<TableRefreshPayload>>>()
        transport.setGetHandler((call) => {
            const offset = call.rangeOffset ?? 0
            const deferred = createDeferred<TableRefreshPayload>()
            deferredByOffset.set(offset, deferred)
            return deferred.promise
        })
        const resolveChunk = async (offset: number): Promise<void> => {
            deferredByOffset
                .get(offset)
                ?.resolve(
                    rangePayload(basePayload as unknown as TableRefreshPayload, offset, 200, TOTAL_MILLION_ROWS),
                )
            await flushPromises()
            await nextTick()
        }

        const { table } = createScopedTable(basePayload, { transport, syncUrl: false })
        const wrapper = mount(TableGrid, { props: { table } })
        await flushPromises()
        const scrollEl = wrapper.find('[data-tabula-scroll-container]').element as HTMLElement

        table.scrollToRow(TOTAL_MILLION_ROWS - 1)
        await waitForRaf()
        const lastChunkOffset = Math.floor((TOTAL_MILLION_ROWS - 1) / 200) * 200
        await resolveChunk(lastChunkOffset)
        table.setFocusedRow(`row-${TOTAL_MILLION_ROWS}`)

        // Walk upward across the chunk boundary: the previous chunk is still loading, focus must stay
        // put until it arrives, then jump to the pending target row.
        const rowsInLastChunk = TOTAL_MILLION_ROWS - lastChunkOffset
        for (let step = 0; step < rowsInLastChunk - 1; step++) {
            table.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowUp' }))
            await waitForRaf()
            const expectedIndex = TOTAL_MILLION_ROWS - 2 - step
            expect(table.focusedRowKey.value).toBe(`row-${expectedIndex + 1}`)
            expectRowFullyVisible(wrapper, scrollEl, expectedIndex)
        }

        table.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowUp' }))
        await waitForRaf()
        const targetIndex = lastChunkOffset - 1
        // Target chunk has not arrived: focus must not have moved away from the old row.
        expect(table.focusedRowKey.value).toBe(`row-${lastChunkOffset + 1}`)
        await resolveChunk(lastChunkOffset - 200)
        await waitForRaf()
        expect(table.focusedRowKey.value).toBe(`row-${targetIndex + 1}`)
        expectRowFullyVisible(wrapper, scrollEl, targetIndex)

        wrapper.unmount()
    })

    it('does not request chunks beyond a shrunken total after a filter reduces the result set', async () => {
        const requests: TableHttpRequest[] = []
        const basePayload = createTablePayload({
            schema: {
                name: 'shrink_total',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                filters: [
                    createFilterSchema({
                        key: 'status',
                        label: 'Status',
                        type: 'select',
                        options: [{ value: 'active', label: 'Active' }],
                    }),
                ],
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 100_000 },
        })
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                const offsetMatch = /range_offset=(\d+)/.exec(input.url)
                if (offsetMatch?.[1]) {
                    return {
                        status: 200,
                        headers: {},
                        data: rangePayload(
                            basePayload as unknown as TableRefreshPayload,
                            Number(offsetMatch[1]),
                            200,
                            100_000,
                        ) as TResponse,
                    }
                }
                const filtered = input.url.includes('status')
                return {
                    status: 200,
                    headers: {},
                    data: rangePayload(
                        basePayload as unknown as TableRefreshPayload,
                        0,
                        200,
                        filtered ? 150 : 100_000,
                    ) as TResponse,
                }
            },
        }
        const { table } = createScopedTable(basePayload, {
            transport: createFetchTransport({ httpClient }),
            httpClient,
            syncUrl: false,
        })
        table.scrollToRow(50_000)
        await waitForRaf()
        requests.length = 0

        table.setFilter('status', 'active')
        await waitForRaf()

        const offsets = requests
            .map((r) => /range_offset=(\d+)/.exec(r.url)?.[1])
            .filter((v): v is string => v !== undefined)
            .map(Number)
        expect(offsets.every((offset) => offset < 150)).toBe(true)
        expect(table.virtualWindow.value.total).toBe(150)
    })

    it('makes the bounded virtual scroll container keyboard-focusable with a labelled region', async () => {
        const payload = createTablePayload({
            schema: {
                name: 'focusable_scroll',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 5000 },
        })
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        const scroller = wrapper.find('[data-tabula-scroll-container]')
        expect(scroller.attributes('tabindex')).toBe('0')
        expect(scroller.attributes('role')).toBe('region')
        expect(scroller.attributes('aria-label')).toBeTruthy()
        expect(scroller.classes().join(' ')).toContain('focus-visible:outline-2')
        wrapper.unmount()

        const plain = createTablePayload({
            schema: { name: 'plain_scroll', max_height: null },
            rows: makeRowsSlice(0, 3),
        })
        const plainWrapper = mount(DataTable, {
            props: { initial: plain, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        const plainScroller = plainWrapper.find('[data-tabula-scroll-container]')
        expect(plainScroller.attributes('tabindex')).toBeUndefined()
        expect(plainScroller.attributes('role')).toBeUndefined()
        plainWrapper.unmount()
    })

    it('refetches visible chunks after a quick-create insert shifts row boundaries, keeping scroll position', async () => {
        const transport = createMockTransport()
        const basePayload = createTablePayload({
            schema: {
                name: 'insert_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                quick_create: {
                    position: 'top',
                    trigger_label: 'Add',
                    fields: [{ name: 'name', label: 'Name', type: 'text', default: 'New' }],
                },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 100_000 },
        })
        let serverTotal = 100_000
        transport.setGetHandler((call) =>
            rangePayload(
                basePayload as unknown as TableRefreshPayload,
                call.rangeOffset ?? 0,
                call.rangeLimit ?? 200,
                serverTotal,
            ),
        )
        const { table } = createScopedTable(basePayload, { transport, syncUrl: false })
        table.scrollToRow(5000)
        await waitForRaf()
        expect(table.virtualChunkStats.value.loadedChunks).toBeGreaterThan(1)
        transport.resetCalls()

        serverTotal = 100_001
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            message: 'Created',
            refresh: 'row',
            row: createTableRow({ _key: 'created', cells: { id: 0, name: 'Created' } }),
            meta: {},
        })
        await table.submitQuickCreate()
        await waitForRaf()

        expect(table.virtualWindow.value.total).toBe(100_001)
        const offsets = transport.getCalls.map((c) => c.rangeOffset ?? 0)
        expect(offsets).toContain(5000)
        expect(offsets).not.toContain(0)
        expect(table.virtualWindow.value.start).toBeGreaterThan(4900)
    })

    it('refetches the previous state after a failed state change is reverted', async () => {
        const requests: TableHttpRequest[] = []
        const basePayload = createTablePayload({
            schema: {
                name: 'revert_after_failure',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'recent', label: 'Recent', badge_tone: 'info', defaults: null },
                ],
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
        })
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                if (input.url.includes('tab=recent')) {
                    throw new Error('Server error 500')
                }
                return {
                    status: 200,
                    headers: {},
                    data: rangePayload(basePayload as unknown as TableRefreshPayload, 0, 200, 1000) as TResponse,
                }
            },
        }
        const { table } = createScopedTable(basePayload, {
            transport: createFetchTransport({ httpClient }),
            httpClient,
            syncUrl: false,
        })

        table.setTab('recent')
        await waitForRaf()
        expect(table.isError.value).toBe(true)
        requests.length = 0

        table.setTab('all')
        await waitForRaf()
        expect(requests.length).toBeGreaterThan(0)
        expect(table.isError.value).toBe(false)
        expect(table.virtualChunkStats.value.loadedChunks).toBeGreaterThan(0)
    })

    it('computes variable-height layout with mixed heights, monotonic scaled steps, sticky anchor continuity, zero top gap, and tail overflow clamp', () => {
        const mixedHeight = (idx: number): number => [53, 69, 97][idx % 3]!

        // 1) Scaled layout invariants with 1,050,012 mixed-height rows
        const total = TOTAL_MILLION_ROWS
        const estimate = 69
        const viewportHeight = 550
        const maxScroll = MAX_VIRTUAL_SCROLL_HEIGHT - viewportHeight

        for (const scrollTop of [0, 100, 4999, 2_499_873, 4_999_746, maxScroll - 25, maxScroll]) {
            const layout = computeVirtualLayout({
                total,
                estimate,
                viewportHeight,
                scrollTop,
                heightOf: mixedHeight,
            })
            let renderedSum = 0
            for (let i = layout.renderStart; i < layout.renderEnd; i++) {
                renderedSum += mixedHeight(i)
            }
            expect(layout.topSpacerHeight).toBeGreaterThanOrEqual(0)
            expect(layout.topSpacerHeight + renderedSum + layout.bottomSpacerHeight).toBe(
                layout.physicalHeight,
            )
            expect(layout.renderStart).toBeLessThanOrEqual(layout.visibleStart)
            expect(layout.renderEnd).toBeGreaterThanOrEqual(layout.visibleEnd)
        }

        // Tail overflow clamping when final rows are taller than estimate (97px vs 60px)
        const tailTall = computeVirtualLayout({
            total,
            estimate: 60,
            viewportHeight: 550,
            scrollTop: MAX_VIRTUAL_SCROLL_HEIGHT - 550,
            heightOf: () => 97,
        })
        expect(tailTall.renderEnd).toBe(total)
        expect(tailTall.bottomSpacerHeight).toBe(0)
        let tailSum = 0
        for (let i = tailTall.renderStart; i < tailTall.renderEnd; i++) {
            tailSum += 97
        }
        expect(tailTall.topSpacerHeight + tailSum).toBe(MAX_VIRTUAL_SCROLL_HEIGHT)
        expect(tailTall.visibleEnd).toBe(total)

        // Scaled monotonicity across 1px..100px steps with short (24px) and tall (140px) rows
        for (const rowHeight of [24, 53, 140]) {
            let prevVisibleStart = 0
            for (let s = 0; s <= 4000; s += 19) {
                const l = computeVirtualLayout({
                    total,
                    estimate: 69,
                    viewportHeight: 550,
                    scrollTop: s,
                    heightOf: (idx) => (idx % 2 === 0 ? rowHeight : 69),
                })
                expect(l.visibleStart).toBeGreaterThanOrEqual(prevVisibleStart)
                prevVisibleStart = l.visibleStart
            }
        }

        // 2) Unscaled sticky anchor advances smoothly past 2 * viewport and prevents top blank gap near row 0
        let sticky: VirtualAnchor | null = null
        let prevAnchorIdx = 0
        for (let s = 0; s <= 3000; s += 100) {
            const l = computeVirtualLayout({
                total: 200,
                estimate: 69,
                viewportHeight: 550,
                scrollTop: s,
                heightOf: mixedHeight,
                stickyAnchor: sticky,
            })
            sticky = l.anchor
            expect(l.anchor.index).toBeGreaterThanOrEqual(prevAnchorIdx)
            prevAnchorIdx = l.anchor.index
            expect(l.topSpacerHeight).toBeGreaterThanOrEqual(0)
            // When returning to scrollTop <= 0.5, stickyAnchor is ignored and row 0 anchors at 0
            const topReset = computeVirtualLayout({
                total: 200,
                estimate: 69,
                viewportHeight: 550,
                scrollTop: 0,
                heightOf: mixedHeight,
                stickyAnchor: sticky,
            })
            expect(topReset.anchor).toEqual({ index: 0, top: 0 })
            expect(topReset.topSpacerHeight).toBe(0)
        }

        // Zero top blank gap when row 0 is taller than estimate and topY > scrollTop + 0.5
        const noTopGap = computeVirtualLayout({
            total: 50,
            estimate: 60,
            viewportHeight: 500,
            scrollTop: 50,
            heightOf: (idx) => (idx === 0 ? 150 : 60),
            stickyAnchor: { index: 1, top: 80 },
        })
        expect(noTopGap.renderStart).toBe(0)
        expect(noTopGap.topSpacerHeight).toBe(0)
        expect(noTopGap.visibleStart).toBe(0)
    })

    it('anchors scrollToRow accurately even with deliberately wrong row_height hints (20px and 200px)', async () => {
        for (const [hintPx, realPx] of [
            [20, 100],
            [200, 40],
        ] as const) {
            vi.restoreAllMocks()
            vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
                this: HTMLElement,
            ) {
                if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                    return {
                        height: realPx,
                        width: 600,
                        top: 0,
                        bottom: realPx,
                        left: 0,
                        right: 600,
                    } as DOMRect
                }
                return { height: 0, width: 0, top: 0, bottom: 0, left: 0, right: 0 } as DOMRect
            })

            const transport = createMockTransport()
            const basePayload = createTablePayload({
                schema: {
                    name: `wrong_hint_${hintPx}`,
                    virtualization: { enabled: true, chunk_size: 200, row_height: hintPx },
                },
                rows: makeRowsSlice(0, 200),
                meta: { total: 1000 },
            })
            transport.setGetHandler((call) =>
                rangePayload(
                    basePayload as unknown as TableRefreshPayload,
                    call.rangeOffset ?? 0,
                    call.rangeLimit ?? 200,
                    1000,
                ),
            )
            const { table } = createScopedTable(basePayload, { transport, syncUrl: false })
            const wrapper = mount(TableGrid, { props: { table } })
            await flushPromises()
            await nextTick()

            const scrollEl = wrapper.find('[data-tabula-scroll-container]').element as HTMLElement

            for (const targetIdx of [0, 1, 500, 995, 999]) {
                table.scrollToRow(targetIdx)
                await waitForRaf()
                const top = renderedRowTop(wrapper, targetIdx, realPx)
                expect(top, `hint=${hintPx}, target=${targetIdx}`).not.toBeNull()
                expect(top!).toBeGreaterThanOrEqual(scrollEl.scrollTop - 1)
                expect(top! + realPx).toBeLessThanOrEqual(scrollEl.scrollTop + 600 + 1)
            }

            wrapper.unmount()
        }
    })

    it('invalidates and re-measures on explicit table triggers without row ResizeObservers and preserves anchor across density & remeasure()', async () => {
        const addEventSpy = vi.spyOn(window, 'addEventListener')
        const removeEventSpy = vi.spyOn(window, 'removeEventListener')

        let currentDensity: 'compact' | 'comfortable' | 'spacious' = 'comfortable'
        let currentWrap = false
        let extraHeight = 0
        let expandedDetailHeight = 140
        let colResizeExtra = 0

        const rowHeightFor = (idx: number): number => {
            const base =
                currentDensity === 'compact' ? 38 : currentDensity === 'spacious' ? 76 : 53
            const wrapBump = currentWrap ? (idx % 2 === 0 ? 22 : 10) : idx % 3 === 0 ? 16 : 0
            return base + wrapBump + colResizeExtra + extraHeight
        }

        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
            this: HTMLElement,
        ) {
            if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                const idx = Number(this.getAttribute('data-tabula-virtual-index'))
                const h = rowHeightFor(idx)
                return { height: h, width: 600, top: 0, bottom: h, left: 0, right: 600 } as DOMRect
            }
            if (this.hasAttribute('data-tabula-expanded-row')) {
                return {
                    height: expandedDetailHeight,
                    width: 600,
                    top: 0,
                    bottom: expandedDetailHeight,
                    left: 0,
                    right: 600,
                } as DOMRect
            }
            return { height: 0, width: 0, top: 0, bottom: 0, left: 0, right: 0 } as DOMRect
        })

        const transport = createMockTransport()
        const basePayload = createTablePayload({
            schema: {
                name: 'explicit_triggers_virtual',
                virtualization: { enabled: true, chunk_size: 200, row_height: 60 },
                capabilities: {
                    row_expanding: true,
                    column_visibility: true,
                    column_pinning: true,
                    column_ordering: true,
                    column_resizing: true,
                    component_interactions: true,
                },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: true,
                    mode: 'lazy',
                },
                row_actions: [makeEditAction()],
            },
            endpoints: { row_details: '/tabula/details/{row}' },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true, pinnable: true, toggleable: true }),
                createColumnSchema({
                    key: 'name',
                    label: 'Name',
                    sortable: true,
                    pinnable: true,
                    toggleable: true,
                    component: {
                        name: 'tabula:text',
                        props: {},
                        interactions: [{ name: 'rename' } satisfies ColumnComponentInteractionSchema],
                    },
                }),
            ],
            rows: makeRowsSlice(0, 200),
            meta: { total: 1000 },
        })
        transport.setGetHandler((call) =>
            rangePayload(
                basePayload as unknown as TableRefreshPayload,
                call.rangeOffset ?? 0,
                call.rangeLimit ?? 200,
                1000,
            ),
        )
        const detailDeferred = createDeferred<{
            row_key: string
            heading: string
            sections: Array<{ key: string; title: string; type: 'fields'; tab: string; data: Record<string, unknown> }>
            actions: []
        }>()
        transport.setRowDetailsHandler(() => detailDeferred.promise)

        const { table } = createScopedTable(basePayload, { transport, syncUrl: false })
        const wrapper = mount(DataTable, {
            props: { initial: basePayload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // Capture DataTable's table handle (mounted via TableGrid inside DataTable)
        const gridComp = wrapper.findComponent(TableGrid)
        const dtTable = (gridComp.props() as Record<string, unknown>).table as ReturnType<
            typeof useServerTable<Record<string, unknown>>
        >

        // Passive window resize listener is registered
        expect(
            addEventSpy.mock.calls.some(
                ([evt, , opts]) =>
                    evt === 'resize' &&
                    typeof opts === 'object' &&
                    opts !== null &&
                    (opts as AddEventListenerOptions).passive === true,
            ),
        ).toBe(true)

        // 1) Mid-scroll density transitions preserve anchor row
        dtTable.scrollToRow(300)
        await waitForRaf()
        const anchorBeforeDensity = dtTable.virtualWindow.value.start
        expect(anchorBeforeDensity).toBe(300)

        currentDensity = 'compact'
        dtTable.setDensity('compact')
        await waitForRaf()
        expect(Math.abs(dtTable.virtualWindow.value.start - anchorBeforeDensity)).toBeLessThanOrEqual(1)

        currentDensity = 'spacious'
        dtTable.setDensity('spacious')
        await waitForRaf()
        expect(Math.abs(dtTable.virtualWindow.value.start - anchorBeforeDensity)).toBeLessThanOrEqual(1)

        currentDensity = 'comfortable'
        dtTable.setDensity('comfortable')
        await waitForRaf()

        // 2) Wrap mode change updates rendered row count / spacers
        const countBeforeWrap = wrapper.findAll('tr[data-tabula-row]').length
        currentWrap = true
        dtTable.setWrapMode('wrap')
        await waitForRaf()
        expect(wrapper.findAll('tr[data-tabula-row]').length).toBeLessThanOrEqual(countBeforeWrap)
        currentWrap = false
        dtTable.setWrapMode('truncate')
        await waitForRaf()

        // 3) Column sizing / visibility / pinning / ordering invalidate & remeasure
        colResizeExtra = 20
        dtTable.columnSizing.value = { name: 320 }
        await waitForRaf()
        const bottomAfterSizing = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style.height,
            10,
        )
        expect(bottomAfterSizing).toBeGreaterThan(0)

        dtTable.setColumnVisible('id', false)
        await waitForRaf()
        dtTable.setColumnVisible('id', true)
        await waitForRaf()

        dtTable.pinColumn('name', 'left')
        await waitForRaf()
        dtTable.reorderColumns(['name', 'id'])
        await waitForRaf()
        colResizeExtra = 0

        // 4) Dynamic height growth with NO Vue render does not update spacers until remeasure() is called
        dtTable.scrollToRow(250)
        await waitForRaf()
        const anchorBeforeRemeasure = dtTable.virtualWindow.value.start
        const visibleCountBeforeGrowth = dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start

        extraHeight = 140
        // No Vue re-render yet -> window still shows pre-growth row count
        expect(dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start).toBe(
            visibleCountBeforeGrowth,
        )

        dtTable.remeasure()
        await waitForRaf()
        expect(dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start).toBeLessThan(
            visibleCountBeforeGrowth,
        )
        expect(
            Math.abs(dtTable.virtualWindow.value.start - anchorBeforeRemeasure),
        ).toBeLessThanOrEqual(1)
        extraHeight = 0
        dtTable.remeasure()
        await waitForRaf()

        // 5) Window resize triggers rAF-coalesced remeasure
        extraHeight = 80
        window.dispatchEvent(new Event('resize'))
        window.dispatchEvent(new Event('resize'))
        await waitForRaf()
        expect(dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start).toBeLessThan(
            visibleCountBeforeGrowth,
        )
        extraHeight = 0
        dtTable.remeasure()
        await waitForRaf()

        // 6) Inline edit (patchRow) & action commit & expanded detail toggle + async load + detail tab switch
        dtTable.scrollToRow(0)
        await waitForRaf()
        const row1 = makeRowsSlice(0, 1)[0]!
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: createTableRow({ _key: 'row-1', cells: { id: 1, name: 'Edited 1' } }),
            meta: {},
        })
        await dtTable.invokeCellInteraction('row-1', 'name', 'rename', { value: 'Edited 1' })
        await waitForRaf()

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Updated',
            refresh: 'row',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: null,
            row: createTableRow({ _key: 'row-1', cells: { id: 1, name: 'Acted 1' } }),
            meta: {},
        })
        await dtTable.triggerAction(makeEditAction(), 'row', row1)
        await waitForRaf()

        // Expand row 1 -> async detail fetch resolves -> switch detail tab -> triggers remeasure
        const expandPromise = dtTable.toggleRowExpanded('row-1')
        await nextTick()
        await vi.dynamicImportSettled()
        await waitForRaf()
        expect(wrapper.find('tr[data-tabula-expanded-row="row-1"]').exists()).toBe(true)

        expandedDetailHeight = 220
        detailDeferred.resolve({
            row_key: 'row-1',
            heading: 'Row 1 Detail',
            sections: [
                {
                    key: 's1',
                    title: 'Overview',
                    type: 'fields',
                    tab: 'Overview',
                    data: { items: [{ label: 'Field', value: 'Val' }] },
                },
                {
                    key: 's2',
                    title: 'Audit',
                    type: 'fields',
                    tab: 'Audit',
                    data: { items: [{ label: 'Log', value: 'Entry' }] },
                },
            ],
            actions: [],
        })
        await expandPromise
        await nextTick()
        await vi.dynamicImportSettled()
        await waitForRaf()

        const visibleAfterExpand = dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start
        expandedDetailHeight = 320
        const auditTab = wrapper
            .findAll('tr[data-tabula-expanded-row="row-1"] [role="tab"]')
            .find((el) => el.text().includes('Audit'))
        expect(auditTab).toBeDefined()
        await auditTab!.trigger('click')
        await waitForRaf()
        expect(
            dtTable.virtualWindow.value.end - dtTable.virtualWindow.value.start,
        ).toBeLessThanOrEqual(visibleAfterExpand)

        // 7) Broadcast refresh (applyRealtimeUpdates) & retry reset cleanly
        await dtTable.applyRealtimeUpdates()
        await waitForRaf()
        await dtTable.retry()
        await waitForRaf()
        expect(dtTable.virtualWindow.value.start).toBe(0)

        // Unmount cleans up window resize listener and remeasure() is safe when unmounted/non-virtual
        wrapper.unmount()
        expect(
            removeEventSpy.mock.calls.some(([evt]) => evt === 'resize'),
        ).toBe(true)
        expect(() => dtTable.remeasure()).not.toThrow()
        expect(() => table.remeasure()).not.toThrow()
    })

    it('never writes scrollContainer.scrollTop programmatically during normal scrolling (zero scroll reset loops)', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'no_scroll_loop',
                virtualization: { enabled: true, chunk_size: 200, row_height: 60 },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })
        transport.setGetHandler((call) =>
            rangePayload(
                payload as unknown as TableRefreshPayload,
                call.rangeOffset ?? 0,
                call.rangeLimit ?? 200,
                TOTAL_MILLION_ROWS,
            ),
        )
        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
            this: HTMLElement,
        ) {
            if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                const idx = Number(this.getAttribute('data-tabula-virtual-index'))
                const h = [53, 69, 97][idx % 3]!
                return { height: h, width: 600, top: 0, bottom: h, left: 0, right: 600 } as DOMRect
            }
            return { height: 0, width: 0, top: 0, bottom: 0, left: 0, right: 0 } as DOMRect
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const wrapper = mount(TableGrid, { props: { table } })
        await flushPromises()
        await nextTick()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        expect(scrollEl.style.overflowAnchor).toBe('none')

        let currentScrollTop = 0
        let programmaticWrites = 0
        let allowTestWrite = false
        Object.defineProperty(scrollEl, 'scrollTop', {
            configurable: true,
            get() {
                return currentScrollTop
            },
            set(value: number) {
                if (!allowTestWrite) {
                    programmaticWrites++
                }
                currentScrollTop = value
            },
        })

        let prevStart = 0
        for (let step = 1; step <= 20; step++) {
            allowTestWrite = true
            scrollEl.scrollTop = step * 100
            allowTestWrite = false
            await scrollContainer.trigger('scroll')
            await waitForRaf()
            expect(table.virtualWindow.value.start).toBeGreaterThanOrEqual(prevStart)
            prevStart = table.virtualWindow.value.start
        }
        expect(programmaticWrites).toBe(0)

        wrapper.unmount()
    })

    it('useVirtualMeasurement invalidates single index without wiping cache and documents remeasure', () => {
        const heights = [50, 70, 90]
        const mockTable = {
            querySelectorAll: () =>
                heights.map((h, i) => ({
                    getAttribute: (name: string) =>
                        name === 'data-tabula-virtual-index' ? String(i) : null,
                    hasAttribute: (name: string) => name === 'data-tabula-row',
                    getBoundingClientRect: () => ({ height: h }),
                    offsetHeight: h,
                    nextElementSibling: null,
                })),
        } as unknown as HTMLElement

        const m = useVirtualMeasurement({
            isActive: () => true,
            getTable: () => mockTable,
            fallbackEstimate: () => 44,
        })
        m.measure()
        expect(m.heightOf(0)).toBe(50)
        expect(m.heightOf(1)).toBe(70)
        expect(m.heightOf(2)).toBe(90)
        expect(m.estimate.value).toBe(70)

        const vBefore = m.version.value
        m.invalidate({ index: 1 })
        expect(m.heightOf(0)).toBe(50)
        expect(m.heightOf(1)).toBeUndefined()
        expect(m.heightOf(2)).toBe(90)
        expect(m.version.value).toBe(vBefore + 1)

        // Evicting an uncached index is a no-op
        m.invalidate({ index: 999 })
        expect(m.version.value).toBe(vBefore + 1)
    })

    it('normalizes wheel deltas and computes exact scaled wheel steps with sub-pixel remainder and boundary chaining', () => {
        expect(WHEEL_LINE_HEIGHT_PX).toBe(40)

        // normalizeWheelDeltaY across pixel, line, page, and invalid inputs
        expect(normalizeWheelDeltaY(100, 0, 560)).toBe(100)
        expect(normalizeWheelDeltaY(-24.5, 0, 560)).toBe(-24.5)
        expect(normalizeWheelDeltaY(3, 1, 560)).toBe(120)
        expect(normalizeWheelDeltaY(-2, 1, 560)).toBe(-80)
        expect(normalizeWheelDeltaY(1, 2, 560)).toBe(560)
        expect(normalizeWheelDeltaY(-1, 2, 0)).toBe(-1)
        expect(normalizeWheelDeltaY(-1, 2, -20)).toBe(-1)
        expect(normalizeWheelDeltaY(0, 0, 560)).toBe(0)
        expect(normalizeWheelDeltaY(-0, 0, 560)).toBe(0)
        expect(normalizeWheelDeltaY(Number.NaN, 0, 560)).toBe(0)
        expect(normalizeWheelDeltaY(Number.POSITIVE_INFINITY, 1, 560)).toBe(0)
        expect(normalizeWheelDeltaY(10, Number.NaN, 560)).toBe(0)
        expect(normalizeWheelDeltaY(1, 2, Number.NaN)).toBe(0)

        // computeVirtualScrollScale and VirtualLayout.scrollScale
        expect(computeVirtualScrollScale({ total: 0, estimate: 63, viewportHeight: 560 })).toBe(1)
        expect(computeVirtualScrollScale({ total: 500, estimate: 63, viewportHeight: 560 })).toBe(1)
        expect(
            computeVirtualScrollScale({
                total: 1_029_011,
                estimate: 63,
                viewportHeight: MAX_VIRTUAL_SCROLL_HEIGHT,
            }),
        ).toBe(1)

        const expectedScaledRatio =
            (1_029_011 * 63 - 560) / (MAX_VIRTUAL_SCROLL_HEIGHT - 560)
        expect(
            computeVirtualScrollScale({
                total: 1_029_011,
                estimate: 63,
                viewportHeight: 560,
            }),
        ).toBeCloseTo(expectedScaledRatio, 10)

        const emptyLayout = computeVirtualLayout({
            total: 0,
            estimate: 63,
            viewportHeight: 560,
            scrollTop: 0,
            heightOf: () => undefined,
        })
        expect(emptyLayout.scrollScale).toBe(1)

        const unscaledLayout = computeVirtualLayout({
            total: 500,
            estimate: 63,
            viewportHeight: 560,
            scrollTop: 0,
            heightOf: () => undefined,
        })
        expect(unscaledLayout.scrollScale).toBe(1)

        const scaledLayout = computeVirtualLayout({
            total: 1_029_011,
            estimate: 63,
            viewportHeight: 560,
            scrollTop: 0,
            heightOf: () => undefined,
        })
        expect(scaledLayout.scrollScale).toBeCloseTo(expectedScaledRatio, 10)

        // computeScaledWheelStep: basic scaled step
        const maxPhysical = MAX_VIRTUAL_SCROLL_HEIGHT - 560
        const singleStep = computeScaledWheelStep({
            currentScrollTop: 500,
            maxPhysicalScrollTop: maxPhysical,
            logicalDeltaY: 100,
            scaleFactor: expectedScaledRatio,
            remainder: 0,
        })
        expect(singleStep.handled).toBe(true)
        expect(singleStep.nextScrollTop).toBeCloseTo(500 + 100 / expectedScaledRatio, 10)
        expect(singleStep.nextRemainder).toBe(0)

        // Sub-pixel accumulation under integer DOM quantization (both down and up)
        let domScrollTop = 500
        let remainder = 0
        for (let i = 0; i < 25; i++) {
            const step = computeScaledWheelStep({
                currentScrollTop: domScrollTop,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 4,
                scaleFactor: expectedScaledRatio,
                remainder,
                directionReversed: false,
            })
            expect(step.handled).toBe(true)
            const applied = Math.floor(step.nextScrollTop)
            remainder = step.nextScrollTop - applied
            domScrollTop = applied
        }
        // 25 * 4 = 100px logical => ~15.42px physical => domScrollTop advanced by 15px with zero drift
        expect(domScrollTop).toBe(515)
        expect(domScrollTop + remainder).toBeCloseTo(500 + 100 / expectedScaledRatio, 10)

        // Upward sub-pixel accumulation with Math.floor DOM quantization (positive residual while scrolling up)
        remainder = 0
        for (let i = 0; i < 25; i++) {
            const step = computeScaledWheelStep({
                currentScrollTop: domScrollTop,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: -4,
                scaleFactor: expectedScaledRatio,
                remainder,
                directionReversed: false,
            })
            expect(step.handled).toBe(true)
            const applied = Math.floor(step.nextScrollTop)
            remainder = step.nextScrollTop - applied
            domScrollTop = applied
        }
        expect(domScrollTop).toBe(Math.floor(515 - 100 / expectedScaledRatio))
        expect(domScrollTop + remainder).toBeCloseTo(515 - 100 / expectedScaledRatio, 10)

        // Direction reversal discards remainder (5-arg sign check and explicit directionReversed flag)
        const reversedImplicit = computeScaledWheelStep({
            currentScrollTop: 500,
            maxPhysicalScrollTop: maxPhysical,
            logicalDeltaY: -10,
            scaleFactor: 5,
            remainder: 0.8,
        })
        expect(reversedImplicit.nextScrollTop).toBeCloseTo(498, 10)

        const reversedExplicit = computeScaledWheelStep({
            currentScrollTop: 500,
            maxPhysicalScrollTop: maxPhysical,
            logicalDeltaY: 10,
            scaleFactor: 5,
            remainder: 0.8,
            directionReversed: true,
        })
        expect(reversedExplicit.nextScrollTop).toBeCloseTo(502, 10)

        // Boundary and unscaled passthrough
        expect(
            computeScaledWheelStep({
                currentScrollTop: 0,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: -100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: 0, nextRemainder: 0 })

        expect(
            computeScaledWheelStep({
                currentScrollTop: 0.5,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: -100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: 0.5, nextRemainder: 0 })

        expect(
            computeScaledWheelStep({
                currentScrollTop: maxPhysical,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: maxPhysical, nextRemainder: 0 })

        expect(
            computeScaledWheelStep({
                currentScrollTop: maxPhysical - 0.5,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: maxPhysical - 0.5, nextRemainder: 0 })

        // Scrolling inward from boundaries IS handled
        expect(
            computeScaledWheelStep({
                currentScrollTop: 0,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }).handled,
        ).toBe(true)
        expect(
            computeScaledWheelStep({
                currentScrollTop: maxPhysical,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: -100,
                scaleFactor: expectedScaledRatio,
                remainder: 0,
            }).handled,
        ).toBe(true)

        // Unscaled / zero / invalid passthrough
        expect(
            computeScaledWheelStep({
                currentScrollTop: 100,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 100,
                scaleFactor: 1,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: 100, nextRemainder: 0 })
        expect(
            computeScaledWheelStep({
                currentScrollTop: 100,
                maxPhysicalScrollTop: 0,
                logicalDeltaY: 100,
                scaleFactor: 5,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: 100, nextRemainder: 0 })
        expect(
            computeScaledWheelStep({
                currentScrollTop: 100,
                maxPhysicalScrollTop: maxPhysical,
                logicalDeltaY: 0,
                scaleFactor: 5,
                remainder: 0,
            }),
        ).toEqual({ handled: false, nextScrollTop: 100, nextRemainder: 0 })
    })

    it('normalizes wheel scroll speed in scaled DataTable without passive warnings, accumulates sub-pixel remainders, and respects boundaries/pin clearing/inner scrollables', async () => {
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {})
        const total = 1_029_011
        const rowHeight = 63
        const viewportHeight = 600
        const maxPhysical = MAX_VIRTUAL_SCROLL_HEIGHT - viewportHeight
        const expectedScale = computeVirtualScrollScale({
            total,
            estimate: rowHeight,
            viewportHeight,
        })
        expect(expectedScale).toBeGreaterThan(6.4)
        expect(expectedScale).toBeLessThan(6.6)

        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'wheel_scaled_table',
                virtualization: { enabled: true, chunk_size: 200, row_height: rowHeight },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total },
        })
        transport.setGetHandler((call) =>
            rangePayload(
                payload as unknown as TableRefreshPayload,
                call.rangeOffset ?? 0,
                call.rangeLimit ?? 200,
                total,
            ),
        )

        // 1) Mounted DataTable: 100px wheel notch advances ~15.4px physical (~1-2 rows) instead of 100px (~10 rows)
        const dtWrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()
        await nextTick()

        const dtScrollEl = dtWrapper.find('[data-tabula-scroll-container]').element as HTMLElement
        const dtGrid = dtWrapper.findComponent(TableGrid)
        const dtTable = (dtGrid.props() as Record<string, unknown>).table as ReturnType<
            typeof useServerTable<Record<string, unknown>>
        >
        expect(dtTable.virtualWindow.value.start).toBe(0)

        const notchEvent = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        dtScrollEl.dispatchEvent(notchEvent)
        await nextTick()

        expect(notchEvent.defaultPrevented).toBe(true)
        const expectedSinglePhysical = 100 / expectedScale
        expect(dtScrollEl.scrollTop).toBeCloseTo(expectedSinglePhysical, 4)
        expect(dtScrollEl.scrollTop).toBeLessThan(20)

        await waitForRaf()
        // ~100px logical / 63px rowHeight = ~1.59 rows => visible start advances by 1 row (1..2 rows, not 10+)
        expect(dtTable.virtualWindow.value.start).toBeGreaterThanOrEqual(1)
        expect(dtTable.virtualWindow.value.start).toBeLessThanOrEqual(2)

        // Multiple wheel notches advance smoothly by ~1-2 rows each
        for (let i = 0; i < 4; i++) {
            const ev = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
            dtScrollEl.dispatchEvent(ev)
            expect(ev.defaultPrevented).toBe(true)
        }
        await waitForRaf()
        // 5 * 100 = 500px logical / 63px ≈ 7.94 rows -> start around 7 or 8
        expect(dtTable.virtualWindow.value.start).toBeGreaterThanOrEqual(7)
        expect(dtTable.virtualWindow.value.start).toBeLessThanOrEqual(8)

        // Line mode (deltaMode: 1) and page mode (deltaMode: 2)
        const topBeforeLine = dtScrollEl.scrollTop
        const lineEvent = new WheelEvent('wheel', { deltaY: 2, deltaMode: 1, cancelable: true })
        dtScrollEl.dispatchEvent(lineEvent)
        expect(lineEvent.defaultPrevented).toBe(true)
        expect(dtScrollEl.scrollTop - topBeforeLine).toBeCloseTo((2 * WHEEL_LINE_HEIGHT_PX) / expectedScale, 4)

        const topBeforePage = dtScrollEl.scrollTop
        const pageEvent = new WheelEvent('wheel', { deltaY: 1, deltaMode: 2, cancelable: true })
        dtScrollEl.dispatchEvent(pageEvent)
        expect(pageEvent.defaultPrevented).toBe(true)
        expect(dtScrollEl.scrollTop - topBeforePage).toBeCloseTo(viewportHeight / expectedScale, 4)

        dtWrapper.unmount()

        // 2) Mounted TableGrid with integer-quantizing scrollTop setter (Chromium behavior) + boundary/passthrough/inner-scroll/pin clearing
        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const wrapper = mount(TableGrid, {
            props: { table },
            slots: {
                'cell-name': ({ value }: { value: unknown }) =>
                    h('div', [
                        h('div', { 'data-test-inner-auto': '', style: { overflowY: 'auto' } }, [
                            h('span', String(value ?? '')),
                        ]),
                        h('div', { 'data-test-inner-visible': '', style: { overflowY: 'visible' } }, [
                            h('span', String(value ?? '')),
                        ]),
                    ]),
            },
        })
        await flushPromises()
        await nextTick()

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement

        let storedScrollTop = 0
        Object.defineProperty(scrollEl, 'scrollTop', {
            configurable: true,
            get() {
                return storedScrollTop
            },
            set(value: number) {
                storedScrollTop = Math.floor(Math.min(maxPhysical, Math.max(0, value)))
            },
        })

        // Repeated small trackpad deltas (4px) advance monotonically without stalling under Math.floor quantization
        for (let i = 0; i < 25; i++) {
            const ev = new WheelEvent('wheel', { deltaY: 4, cancelable: true })
            scrollEl.dispatchEvent(ev)
            expect(ev.defaultPrevented).toBe(true)
        }
        await waitForRaf()
        expect(scrollEl.scrollTop).toBe(15)

        // Reverse upward with small trackpad deltas (-4px) back down cleanly
        for (let i = 0; i < 15; i++) {
            const ev = new WheelEvent('wheel', { deltaY: -4, cancelable: true })
            scrollEl.dispatchEvent(ev)
            expect(ev.defaultPrevented).toBe(true)
        }
        await waitForRaf()
        expect(scrollEl.scrollTop).toBe(Math.floor(15 - 60 / expectedScale))

        // Direction reversal discards accumulated positive remainder immediately
        scrollEl.scrollTop = 200
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        // Accumulate ~0.925px remainder downwards without crossing integer 201
        for (let i = 0; i < 2; i++) {
            const ev = new WheelEvent('wheel', { deltaY: 3, cancelable: true })
            scrollEl.dispatchEvent(ev)
            expect(ev.defaultPrevented).toBe(true)
        }
        expect(scrollEl.scrollTop).toBe(200)
        // Reversing upwards with -1px must drop scrollTop to 199 immediately (remainder reset to 0)
        const reverseEv = new WheelEvent('wheel', { deltaY: -1, cancelable: true })
        scrollEl.dispatchEvent(reverseEv)
        expect(reverseEv.defaultPrevented).toBe(true)
        expect(scrollEl.scrollTop).toBe(199)

        // External scroll jump (without waiting for scroll event) resets stale remainder
        scrollEl.scrollTop = 300
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        for (let i = 0; i < 2; i++) {
            scrollEl.dispatchEvent(new WheelEvent('wheel', { deltaY: 3, cancelable: true }))
        }
        expect(scrollEl.scrollTop).toBe(300)
        scrollEl.scrollTop = 450
        const postJumpEv = new WheelEvent('wheel', { deltaY: 4, cancelable: true })
        scrollEl.dispatchEvent(postJumpEv)
        expect(postJumpEv.defaultPrevented).toBe(true)
        // 4 / ~6.483 ≈ 0.617 < 1, so with stale 0.925 remainder wiped, Math.floor stays 450 instead of jumping to 451
        expect(scrollEl.scrollTop).toBe(450)

        // Boundary passthrough at top (scrollTop = 0, deltaY = -100)
        scrollEl.scrollTop = 0
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        const topBoundaryEv = new WheelEvent('wheel', { deltaY: -100, cancelable: true })
        scrollEl.dispatchEvent(topBoundaryEv)
        expect(topBoundaryEv.defaultPrevented).toBe(false)
        expect(scrollEl.scrollTop).toBe(0)

        // Boundary passthrough at bottom (scrollTop = maxPhysical, deltaY = 100)
        scrollEl.scrollTop = maxPhysical
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        const bottomBoundaryEv = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        scrollEl.dispatchEvent(bottomBoundaryEv)
        expect(bottomBoundaryEv.defaultPrevented).toBe(false)
        expect(scrollEl.scrollTop).toBe(maxPhysical)

        // Horizontal-dominant, pinch-zoom (ctrlKey), metaKey, deltaY === 0, already defaultPrevented
        scrollEl.scrollTop = 500
        await scrollContainer.trigger('scroll')
        await waitForRaf()

        const horizEv = new WheelEvent('wheel', { deltaX: 120, deltaY: 10, cancelable: true })
        scrollEl.dispatchEvent(horizEv)
        expect(horizEv.defaultPrevented).toBe(false)

        const ctrlEv = new WheelEvent('wheel', { deltaY: 100, ctrlKey: true, cancelable: true })
        Object.defineProperty(ctrlEv, 'ctrlKey', { value: true, configurable: true })
        scrollEl.dispatchEvent(ctrlEv)
        expect(ctrlEv.defaultPrevented).toBe(false)

        const metaEv = new WheelEvent('wheel', { deltaY: 100, metaKey: true, cancelable: true })
        Object.defineProperty(metaEv, 'metaKey', { value: true, configurable: true })
        scrollEl.dispatchEvent(metaEv)
        expect(metaEv.defaultPrevented).toBe(false)

        const zeroEv = new WheelEvent('wheel', { deltaY: 0, cancelable: true })
        scrollEl.dispatchEvent(zeroEv)
        expect(zeroEv.defaultPrevented).toBe(false)

        const prePreventedEv = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        prePreventedEv.preventDefault()
        scrollEl.dispatchEvent(prePreventedEv)
        expect(scrollEl.scrollTop).toBe(500)

        // Inner scrollable descendant: delegates when it has headroom, chains to table at its boundary,
        // and ignores non-scrollable overflow-y: visible descendants
        const innerAuto = wrapper.find('[data-test-inner-auto]').element as HTMLElement
        const innerAutoText = innerAuto.querySelector('span') as HTMLElement
        Object.defineProperty(innerAuto, 'scrollHeight', { configurable: true, get: () => 200 })
        Object.defineProperty(innerAuto, 'clientHeight', { configurable: true, get: () => 100 })
        innerAuto.scrollTop = 0

        const innerVisible = wrapper.find('[data-test-inner-visible]').element as HTMLElement
        Object.defineProperty(innerVisible, 'scrollHeight', { configurable: true, get: () => 200 })
        Object.defineProperty(innerVisible, 'clientHeight', { configurable: true, get: () => 100 })

        const innerDownEv = new WheelEvent('wheel', { deltaY: 50, cancelable: true, bubbles: true })
        ;(innerAutoText.firstChild ?? innerAutoText).dispatchEvent(innerDownEv)
        expect(innerDownEv.defaultPrevented).toBe(false)
        expect(scrollEl.scrollTop).toBe(500)

        innerAuto.scrollTop = 100
        const innerAtBottomDownEv = new WheelEvent('wheel', { deltaY: 50, cancelable: true, bubbles: true })
        innerAutoText.dispatchEvent(innerAtBottomDownEv)
        expect(innerAtBottomDownEv.defaultPrevented).toBe(true)
        expect(scrollEl.scrollTop).toBeGreaterThan(500)

        const topAfterChain = scrollEl.scrollTop
        const innerUpEv = new WheelEvent('wheel', { deltaY: -50, cancelable: true, bubbles: true })
        innerAutoText.dispatchEvent(innerUpEv)
        expect(innerUpEv.defaultPrevented).toBe(false)
        expect(scrollEl.scrollTop).toBe(topAfterChain)

        const visibleChildEv = new WheelEvent('wheel', { deltaY: 50, cancelable: true, bubbles: true })
        innerVisible.dispatchEvent(visibleChildEv)
        expect(visibleChildEv.defaultPrevented).toBe(true)

        // Wheel scrolling clears an active scrollToRow pin so it does not snap back
        table.scrollToRow(50_000)
        const pinnedScrollTop = scrollEl.scrollTop
        expect(pinnedScrollTop).toBeGreaterThan(10_000)
        const wheelAfterPinEv = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        scrollEl.dispatchEvent(wheelAfterPinEv)
        expect(wheelAfterPinEv.defaultPrevented).toBe(true)
        const afterWheelFromPin = scrollEl.scrollTop
        expect(afterWheelFromPin).toBeGreaterThan(pinnedScrollTop)
        await waitForRaf()
        expect(scrollEl.scrollTop).toBe(afterWheelFromPin)

        wrapper.unmount()

        // 3) Unscaled virtualized table (total = 500) does NOT intercept wheel events
        const unscaledPayload = createTablePayload({
            schema: {
                name: 'wheel_unscaled_table',
                virtualization: { enabled: true, chunk_size: 200, row_height: rowHeight },
            },
            rows: makeRowsSlice(0, 200),
            meta: { total: 500 },
        })
        const unscaledWrapper = mount(DataTable, {
            props: { initial: unscaledPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        const unscaledScrollEl = unscaledWrapper.find('[data-tabula-scroll-container]').element as HTMLElement
        const unscaledEv = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        unscaledScrollEl.dispatchEvent(unscaledEv)
        expect(unscaledEv.defaultPrevented).toBe(false)
        unscaledWrapper.unmount()

        // 4) Non-virtualized table does NOT intercept wheel events
        const nonVirtualPayload = createTablePayload({
            schema: {
                name: 'wheel_non_virtual_table',
                max_height: '600px',
                virtualization: { enabled: false, chunk_size: 200, row_height: null },
            },
            rows: makeRowsSlice(0, 50),
            meta: { total: 50 },
        })
        const nonVirtualWrapper = mount(DataTable, {
            props: { initial: nonVirtualPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        const nonVirtualScrollEl = nonVirtualWrapper.find('[data-tabula-scroll-container]')
            .element as HTMLElement
        const nonVirtualEv = new WheelEvent('wheel', { deltaY: 100, cancelable: true })
        nonVirtualScrollEl.dispatchEvent(nonVirtualEv)
        expect(nonVirtualEv.defaultPrevented).toBe(false)
        nonVirtualWrapper.unmount()

        expect(
            warnSpy.mock.calls.some((args) => args.join(' ').toLowerCase().includes('passive')),
        ).toBe(false)
    })

    it('preserves high-water locked leaf & utility widths across virtual skeleton chunks, honors columnSizing shrink, clears on layout changes, and keeps virtual spacers borderless', async () => {
        let mockColWidths: Record<string, number> = {
            id: 79.4,
            region_name: 200.4,
        }
        let mockUtilWidths: Record<string, number> = {
            selection: 40,
            rowActions: 291.2,
        }

        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
            this: HTMLElement,
        ) {
            if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                return { height: 44, width: 1200 } as DOMRect
            }
            const colKey = this.getAttribute('data-tabula-col-header')
            if (colKey && mockColWidths[colKey] !== undefined) {
                return { width: mockColWidths[colKey], height: 40 } as DOMRect
            }
            const utilKey = this.getAttribute('data-tabula-pin-util')
            if (utilKey && mockUtilWidths[utilKey] !== undefined) {
                return { width: mockUtilWidths[utilKey], height: 40 } as DOMRect
            }
            return { height: 0, width: 0 } as DOMRect
        })

        const transport = createMockTransport()
        const deferredByOffset = new Map<number, ReturnType<typeof createDeferred<TableRefreshPayload>>>()
        const makeRegionRows = (start: number, count: number) =>
            Array.from({ length: count }, (_, idx) => {
                const rowNum = start + idx + 1
                return createTableRow({
                    _key: `vrow-${rowNum}`,
                    cells: {
                        id: rowNum,
                        region_name: `Region ${rowNum}`,
                    },
                })
            })

        const payload = createTablePayload({
            schema: {
                name: 'virtual_width_lock',
                virtualization: { enabled: true, chunk_size: 200, row_height: 44 },
                capabilities: {
                    row_selection: true,
                    column_pinning: true,
                    column_resizing: true,
                    column_visibility: true,
                    density_toggle: true,
                },
                row_actions: [makeEditAction()],
            },
            columns: [
                createColumnSchema({
                    key: 'id',
                    label: 'ID',
                    width: null,
                    default_pin: 'left',
                    toggleable: true,
                }),
                createColumnSchema({
                    key: 'region_name',
                    label: 'Region Name',
                    width: null,
                    toggleable: true,
                }),
            ],
            rows: makeRegionRows(0, 200),
            meta: { total: TOTAL_MILLION_ROWS },
        })

        transport.setGetHandler((call) => {
            const offset = call.rangeOffset ?? 0
            const deferred = createDeferred<TableRefreshPayload>()
            deferredByOffset.set(offset, deferred)
            return deferred.promise
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const wrapper = mount(TableGrid, { props: { table } })
        await flushPromises()
        await nextTick()

        // Virtual table uses border-separate border-spacing-0 and keeps spacer rows/cells borderless
        const tableEl = wrapper.find('table')
        expect(tableEl.classes()).toContain('border-separate')
        expect(tableEl.classes()).toContain('border-spacing-0')
        expect(tableEl.classes()).not.toContain('border-collapse')
        const topSpacer = wrapper.find('tr[data-tabula-virtual-spacer="top"]')
        expect(topSpacer.classes()).toContain('border-0!')
        expect((topSpacer.element as HTMLElement).style.border).toContain('0px')
        expect(topSpacer.find('td').classes()).toContain('border-0!')
        expect((topSpacer.find('td').element as HTMLElement).style.border).toContain('0px')

        // Loaded chunk 0 captured Math.ceil widths (80px, 201px, 40px, 292px)
        const idTh = () => wrapper.find('th[data-tabula-col-header="id"]').element as HTMLElement
        const regionTh = () =>
            wrapper.find('th[data-tabula-col-header="region_name"]').element as HTMLElement
        const actionsTh = () =>
            wrapper.find('th[data-tabula-pin-util="rowActions"]').element as HTMLElement
        expect(idTh().style.width).toBe('80px')
        expect(regionTh().style.width).toBe('201px')
        expect(regionTh().style.minWidth).toBe('201px')
        expect(actionsTh().style.width).toBe('292px')
        expect(actionsTh().style.minWidth).toBe('292px')

        // Scroll to unloaded chunk 2 (offset 400) -> simulate natural intrinsic collapse in mock if unlocked
        mockColWidths = { id: 48, region_name: 109 }
        mockUtilWidths = { selection: 40, rowActions: 88 }
        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const scrollEl = scrollContainer.element as HTMLElement
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 410,
            total: TOTAL_MILLION_ROWS,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()

        // Virtual skeleton rows render WITHOUT losing locked header/cell widths
        const vskRows = wrapper.findAll('tr[data-tabula-virtual-skeleton="true"]')
        expect(vskRows.length).toBeGreaterThan(0)
        expect(regionTh().style.width).toBe('201px')
        expect(actionsTh().style.width).toBe('292px')
        const vskTds = vskRows[0]!.findAll('td')
        expect(vskTds).toHaveLength(4)
        expect((vskTds[0]!.element as HTMLElement).style.width).toBe('40px')
        expect((vskTds[1]!.element as HTMLElement).style.width).toBe('80px')
        expect((vskTds[2]!.element as HTMLElement).style.width).toBe('201px')
        expect((vskTds[3]!.element as HTMLElement).style.width).toBe('292px')

        // Resolve chunk 2 with narrower content -> monotonic high-water mark preserves 201px & 292px
        deferredByOffset.get(400)!.resolve({
            ...payload,
            schema: null,
            data: makeRegionRows(400, 200),
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: 200,
                total: TOTAL_MILLION_ROWS,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: 401,
                to: 600,
                next_cursor: null,
                prev_cursor: null,
                has_more: true,
                has_previous: true,
                virtual: { offset: 400, limit: 200, total: TOTAL_MILLION_ROWS },
            },
        })
        await flushPromises()
        await nextTick()
        expect(regionTh().style.width).toBe('201px')
        expect(actionsTh().style.width).toBe('292px')

        // Scroll to chunk 3 (offset 600) where a loaded row expands region_name to 245px -> bumps high-water mark to 245px
        mockColWidths = { id: 80, region_name: 245 }
        mockUtilWidths = { selection: 40, rowActions: 292 }
        scrollEl.scrollTop = computeScrollTopForRow({
            index: 610,
            total: TOTAL_MILLION_ROWS,
            rowHeight: 44,
            viewportHeight: 600,
        })
        await scrollContainer.trigger('scroll')
        await waitForRaf()
        deferredByOffset.get(600)!.resolve({
            ...payload,
            schema: null,
            data: makeRegionRows(600, 200),
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: 200,
                total: TOTAL_MILLION_ROWS,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: 601,
                to: 800,
                next_cursor: null,
                prev_cursor: null,
                has_more: true,
                has_previous: true,
                virtual: { offset: 600, limit: 200, total: TOTAL_MILLION_ROWS },
            },
        })
        await flushPromises()
        await nextTick()
        expect(regionTh().style.width).toBe('245px')

        // Explicit columnSizing allows shrinking region_name below high-water mark without fighting the lock
        table.columnSizing.value = { region_name: 115 }
        await nextTick()
        expect(regionTh().style.width).toBe('115px')
        expect(actionsTh().style.width).toBe('292px')

        // Changing density clears locked widths and allows re-measuring at new density
        table.columnSizing.value = {}
        mockColWidths = { id: 72, region_name: 170 }
        mockUtilWidths = { selection: 36, rowActions: 250 }
        table.setDensity('compact')
        await flushPromises()
        await nextTick()
        expect(regionTh().style.width).toBe('170px')
        expect(actionsTh().style.width).toBe('250px')

        // Changing wrapMode & visible columns also clears locked widths and re-measures
        mockColWidths = { id: 74, region_name: 145 }
        table.setWrapMode('wrap')
        await flushPromises()
        await nextTick()
        expect(regionTh().style.width).toBe('145px')

        mockColWidths = { id: 74, region_name: 158 }
        table.setColumnVisible('id', false)
        await flushPromises()
        await nextTick()
        expect(regionTh().style.width).toBe('158px')

        wrapper.unmount()
    })
})

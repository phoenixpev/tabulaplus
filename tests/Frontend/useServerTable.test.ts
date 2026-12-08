import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, nextTick, type EffectScope } from 'vue'
import TextCell from '../../resources/js/cells/TextCell.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import { builtInCellComponents } from '../../resources/js/registry/componentRegistry'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('useServerTable', () => {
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
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
    })

    it('hydrates initial payload without duplicate GET and debounces search with disposal cleanup', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                search: {
                    placeholder: 'Search...',
                    debounce_ms: 250,
                    min_length: 2,
                    max_length: 10,
                },
            },
        })

        const { scope, table } = createScopedTable(payload, {
            transport,
            syncUrl: false,
        })

        expect(table.rows.value).toHaveLength(2)
        expect(table.transportMode.value).toBe('fetch')
        expect(transport.getCalls).toHaveLength(0)

        table.setSearch('a')
        expect(table.searchInput.value).toBe('a')
        vi.advanceTimersByTime(300)
        await nextTick()
        expect(transport.getCalls).toHaveLength(0)

        table.setSearch('  alice-johnson-extra  ')
        vi.advanceTimersByTime(100)
        expect(transport.getCalls).toHaveLength(0)

        vi.advanceTimersByTime(150)
        await nextTick()
        expect(table.queryState.value.search).toBe('alice-john')
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.search).toBe('alice-john')

        table.setSearch('bob')
        scope.stop()
        vi.advanceTimersByTime(500)
        await nextTick()
        expect(transport.getCalls).toHaveLength(1)
    })

    it('manages filters, dependent filter cascading, activeFilterChips, and clearAllFilters', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
                ],
                filter_presets: [{ key: 'vip', label: 'VIP Accounts' }],
            },
            filters: [
                createFilterSchema({
                    key: 'country',
                    label: 'Country',
                    type: 'select',
                    options: [{ value: 'US', label: 'United States' }],
                }),
                createFilterSchema({
                    key: 'city',
                    label: 'City',
                    type: 'select',
                    depends_on: 'country',
                    options: [{ value: 'NYC', label: 'New York' }],
                }),
                createFilterSchema({
                    key: 'verified',
                    label: 'Verified',
                    type: 'boolean',
                }),
            ],
            state: {
                page: 3,
                tab: 'open',
                filter_presets: ['vip'],
                filters: {
                    country: 'US',
                    city: 'NYC',
                    verified: true,
                },
            },
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        expect(table.hasActiveFilters.value).toBe(true)
        expect(table.activeFilterChips.value.map((chip) => chip.key)).toEqual([
            '_tab',
            '_preset_vip',
            'country',
            'city',
            'verified',
        ])
        expect(table.activeFilterChips.value.find((c) => c.key === 'country')?.valueLabel).toBe(
            'United States',
        )

        table.clearFilter('country')
        await nextTick()
        expect(table.queryState.value.filters['country']).toBeUndefined()
        expect(table.queryState.value.filters['city']).toBeUndefined()
        expect(table.queryState.value.filters['verified']).toBe(true)
        expect(table.queryState.value.page).toBe(1)

        const presetChip = table.activeFilterChips.value.find((c) => c.key === '_preset_vip')
        presetChip?.clear()
        await nextTick()
        expect(table.queryState.value.filter_presets).toEqual([])

        table.clearAllFilters()
        await nextTick()
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.tab).toBe('all')
        expect(table.hasActiveFilters.value).toBe(false)
    })

    it('supports single and multi-column sort toggling while respecting capabilities', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Name', sortable: true }),
                createColumnSchema({ key: 'email', label: 'Email', sortable: false }),
            ],
            schema: {
                capabilities: { multi_sort: true, max_sort_columns: 2 },
            },
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        table.toggleSort('email')
        expect(table.queryState.value.sort).toEqual([])

        table.toggleSort('name')
        await nextTick()
        expect(table.queryState.value.sort).toEqual([{ column: 'name', direction: 'asc' }])

        table.toggleSort('id', true)
        await nextTick()
        expect(table.queryState.value.sort).toEqual([
            { column: 'name', direction: 'asc' },
            { column: 'id', direction: 'desc' },
        ])

        table.toggleSort('name')
        await nextTick()
        expect(table.queryState.value.sort).toEqual([{ column: 'name', direction: 'desc' }])

        table.toggleSort('name')
        await nextTick()
        expect(table.queryState.value.sort).toEqual([])

        const singleSortPayload = createTablePayload({
            schema: { capabilities: { multi_sort: false } },
        })
        const { table: singleTable } = createScopedTable(singleSortPayload, {
            transport,
            syncUrl: false,
        })
        singleTable.toggleSort('name')
        singleTable.toggleSort('id', true)
        await nextTick()
        expect(singleTable.queryState.value.sort).toEqual([{ column: 'id', direction: 'desc' }])
    })

    it('navigates Offset, Simple, and Cursor pagination, plus resetAll and retry', async () => {
        const offsetTransport = createMockTransport()
        const cursorTransport = createMockTransport()
        const simpleTransport = createMockTransport()
        const offsetPayload = createTablePayload({
            schema: {
                pagination_mode: 'offset',
                default_per_page: 10,
                per_page_options: [10, 25, 50],
                default_sort: [{ column: 'id', direction: 'asc' }],
            },
            meta: {
                mode: 'offset',
                current_page: 2,
                per_page: 10,
                total: 50,
                last_page: 5,
                has_more: true,
                has_previous: true,
            },
            state: {
                page: 2,
                per_page: 10,
                sort: [{ column: 'id', direction: 'asc' }],
            },
        })

        const { table: offsetTable } = createScopedTable(offsetPayload, {
            transport: offsetTransport,
            syncUrl: false,
        })

        offsetTable.nextPage()
        expect(offsetTable.queryState.value.page).toBe(3)
        offsetTable.previousPage()
        expect(offsetTable.queryState.value.page).toBe(2)
        offsetTable.lastPage()
        expect(offsetTable.queryState.value.page).toBe(5)
        offsetTable.firstPage()
        expect(offsetTable.queryState.value.page).toBe(1)

        offsetTable.setPerPage(999)
        expect(offsetTable.queryState.value.per_page).toBe(10)
        offsetTable.setPerPage(25)
        expect(offsetTable.queryState.value.per_page).toBe(25)
        expect(offsetTable.queryState.value.page).toBe(1)

        offsetTable.setFilter('status', 'active')
        offsetTable.resetAll()
        expect(offsetTable.queryState.value.per_page).toBe(10)
        expect(offsetTable.queryState.value.filters).toEqual({})
        expect(offsetTable.queryState.value.sort).toEqual([{ column: 'id', direction: 'asc' }])

        const cursorPayload = createTablePayload({
            schema: { pagination_mode: 'cursor' },
            meta: {
                mode: 'cursor',
                per_page: 15,
                total: null,
                next_cursor: 'cursor-next',
                prev_cursor: 'cursor-prev',
                has_more: true,
                has_previous: true,
            },
        })
        const { table: cursorTable } = createScopedTable(cursorPayload, {
            transport: cursorTransport,
            syncUrl: false,
        })
        cursorTable.nextPage()
        expect(cursorTable.queryState.value.cursor).toBe('cursor-next')
        expect(cursorTable.queryState.value.page).toBe(1)
        cursorTable.previousPage()
        expect(cursorTable.queryState.value.cursor).toBe('cursor-prev')
        cursorTable.firstPage()
        expect(cursorTable.queryState.value.cursor).toBeNull()

        const simplePayload = createTablePayload({
            schema: { pagination_mode: 'simple' },
            meta: {
                mode: 'simple',
                current_page: 2,
                per_page: 10,
                total: null,
                last_page: null,
                from: 11,
                to: 20,
                has_more: true,
                has_previous: true,
            },
            state: { page: 2, per_page: 10 },
        })
        const { table: simpleTable } = createScopedTable(simplePayload, {
            transport: simpleTransport,
            syncUrl: false,
        })
        simpleTable.lastPage()
        expect(simpleTable.queryState.value.page).toBe(2)
        simpleTable.nextPage()
        expect(simpleTable.queryState.value.page).toBe(3)

        simpleTransport.enqueueGetResponse(new Error('Temporary outage'))
        simpleTable.setPage(4)
        await flushPromises()
        expect(simpleTable.isError.value).toBe(true)
        expect(simpleTable.error.value?.message).toBe('Temporary outage')

        simpleTransport.enqueueGetResponse({
            ...simplePayload,
            schema: null,
            state: { ...simpleTable.queryState.value },
        })
        await simpleTable.retry()
        expect(simpleTable.isError.value).toBe(false)
        expect(simpleTable.error.value).toBeNull()
    })

    it('resolves cell component precedence and handles cell interaction optimistic rollback/conflict', async () => {
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {})
        const transport = createMockTransport()

        const PluginCell = defineComponent({ template: '<span class="plugin-cell" />' })
        const LocalCell = defineComponent({ template: '<span class="local-cell" />' })
        const AsyncCell = defineComponent({ template: '<span class="async-cell" />' })

        const localCol = createColumnSchema({
            key: 'status',
            component: { name: 'custom:status', props: {}, interactions: [] },
        })
        const pluginCol = createColumnSchema({
            key: 'badge',
            component: { name: 'custom:plugin', props: {}, interactions: [] },
        })
        const asyncCol = createColumnSchema({
            key: 'async_col',
            component: { name: 'custom:async', props: {}, interactions: [] },
        })
        const missingCol = createColumnSchema({
            key: 'unknown',
            component: { name: 'missing:cell', props: {}, interactions: [] },
        })

        const payload = createTablePayload({
            columns: [localCol, pluginCol, asyncCol, missingCol],
            rows: [
                createTableRow({
                    _key: 'row-1',
                    _version: 'v1',
                    cells: {
                        status: 'draft',
                        badge: 'ok',
                        async_col: 'val',
                        unknown: 'txt',
                    },
                }),
            ],
        })

        let tbl: ReturnType<typeof useServerTable> | undefined
        const Host = defineComponent({
            setup() {
                tbl = useServerTable(payload, {
                    transport,
                    syncUrl: false,
                    components: {
                        'custom:status': LocalCell,
                        'custom:async': () => Promise.resolve({ default: AsyncCell }),
                    },
                })
                return () => null
            },
        })

        const wrapper = mount(Host, {
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            components: {
                                'custom:status': PluginCell,
                                'custom:plugin': PluginCell,
                            },
                        },
                    ],
                ],
            },
        })

        if (!tbl) {
            throw new Error('Expected table instance to be initialized.')
        }

        expect(tbl.resolveCellComponent(localCol)).toBe(LocalCell)
        expect(tbl.resolveCellComponent(pluginCol)).toBe(PluginCell)
        expect(tbl.resolveCellComponent(asyncCol)).toBeDefined()
        // Headless useServerTable has no built-in cell registry attached, so unknown & built-in keys resolve to null
        expect(tbl.resolveCellComponent(missingCol)).toBeNull()
        expect(warnSpy).toHaveBeenCalledTimes(1)
        expect(tbl.resolveCellComponent(createColumnSchema({ key: 'plain' }))).toBeNull()

        // Passing builtInCellComponents restores built-in cell & TextCell fallback resolution
        const { table: builtInTable } = createScopedTable(payload, {
            transport,
            syncUrl: false,
            builtInCellComponents,
        })
        expect(builtInTable.resolveCellComponent(createColumnSchema({ key: 'plain' }))).toBe(TextCell)
        expect(builtInTable.resolveCellComponent(missingCol)).toBe(TextCell)

        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Invalid status transition',
                status: 422,
                errors: { status: ['Cannot publish'] },
            }),
        )

        await expect(
            tbl.invokeCellInteraction(
                'row-1',
                'status',
                'toggle',
                { next: 'published' },
                { optimisticValue: 'published' },
            ),
        ).rejects.toThrow('Invalid status transition')

        expect(tbl.rows.value[0]?.cells['status']).toBe('draft')
        expect(tbl.cellErrors.value['row-1:status']).toBe('Invalid status transition')
        expect(tbl.busyCells.value.has('row-1:status')).toBe(false)

        const freshRow = createTableRow({
            _key: 'row-1',
            _version: 'v2',
            cells: {
                status: 'archived',
                badge: 'ok',
                async_col: 'val',
                unknown: 'txt',
            },
        })
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Stale row version',
                status: 409,
                code: 'version_conflict',
                data: { code: 'version_conflict', row: freshRow },
            }),
        )

        await expect(
            tbl.invokeCellInteraction(
                'row-1',
                'status',
                'toggle',
                { next: 'published' },
                { optimisticValue: 'published' },
            ),
        ).rejects.toThrow('Stale row version')

        expect(tbl.rows.value[0]?.cells['status']).toBe('archived')
        expect(tbl.rows.value[0]?._version).toBe('v2')

        wrapper.unmount()
    })
})

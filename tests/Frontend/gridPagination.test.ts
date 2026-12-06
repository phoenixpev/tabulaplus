import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, nextTick, ref, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TablePagination from '../../resources/js/components/TablePagination.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/composables/useUrlStateCoordinator'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import type { GridViewModeProps } from '../../resources/js/types/schema'
import type { TableQueryState } from '../../resources/js/types/state'
import type { GridPaginationMeta, SavedViewSchema } from '../../resources/js/types/wire'
import { resolveModePerPageConfig } from '../../resources/js/utils/gridPagination'
import TableGridView from '../../resources/js/views/TableGridView.vue'

const { mockInertiaRouter } = vi.hoisted(() => ({
    mockInertiaRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockInertiaRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function buildGridSchemaOverrides() {
    return {
        name: 'catalog_grid',
        default_per_page: 10,
        per_page_options: [10, 25, 50],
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
                key: 'grid',
                label: 'Grid',
                icon: 'layoutGrid',
                component: 'tabula:view-grid',
                default: false,
                props: {
                    columns: { sm: 1, md: 2, lg: 4 },
                    items_per_row: 4,
                    rows_per_page_options: [2, 3, 5],
                    default_rows_per_page: 3,
                    title_column: 'name',
                    subtitle_column: null,
                    badge_column: null,
                    cover_column: null,
                    meta_columns: [],
                },
            },
        ],
    }
}

describe('GridView itemsPerRow and row-based grid pagination', () => {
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
        window.localStorage.clear()
        mockInertiaRouter.get.mockReset()
        mockInertiaRouter.reload.mockReset()
        mockInertiaRouter.prefetch.mockReset()
        mockInertiaRouter.visit.mockReset()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('renders 5 and 6 columns in TableGridView via items_per_row and clamps 1..6', () => {
        const payload = createTablePayload({
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [
                createTableRow({ _key: '1', cells: { name: 'Card A' } }),
                createTableRow({ _key: '2', cells: { name: 'Card B' } }),
            ],
        })
        const { table } = createScopedTable(payload, { syncUrl: false })

        const mountGrid = (viewProps: GridViewModeProps) =>
            mount(TableGridView, {
                props: {
                    table,
                    rows: payload.data,
                    schema: payload.schema,
                    meta: payload.meta,
                    viewProps,
                    isFetching: false,
                    isPlaceholderData: false,
                    resolveCellComponent: table.resolveCellComponent,
                    invokeCellInteraction: table.invokeCellInteraction,
                    triggerRowAction: table.triggerRowAction,
                },
            })

        const fiveCol = mountGrid({
            items_per_row: 5,
            columns: { sm: 1, md: 2, lg: 3 },
            title_column: 'name',
            subtitle_column: null,
            badge_column: null,
            cover_column: null,
        })
        const fiveGridEl = fiveCol.find('[data-tabula-view="grid"] > div')
        expect(fiveGridEl.classes()).toContain('lg:grid-cols-5')
        expect(fiveGridEl.classes()).toContain('md:grid-cols-2')
        fiveCol.unmount()

        const sixCol = mountGrid({ items_per_row: 6 })
        const sixGridEl = sixCol.find('[data-tabula-view="grid"] > div')
        expect(sixGridEl.classes()).toContain('lg:grid-cols-6')
        expect(sixGridEl.classes()).toContain('md:grid-cols-2')
        sixCol.unmount()

        const singleCol = mountGrid({ items_per_row: 1 })
        const singleGridEl = singleCol.find('[data-tabula-view="grid"] > div')
        expect(singleGridEl.classes()).toContain('lg:grid-cols-1')
        expect(singleGridEl.classes()).toContain('md:grid-cols-1')
        singleCol.unmount()

        const clampedCol = mountGrid({
            items_per_row: 9,
            columns: { sm: 5, md: 6, lg: 2 },
        })
        const clampedGridEl = clampedCol.find('[data-tabula-view="grid"] > div')
        expect(clampedGridEl.classes()).toContain('sm:grid-cols-5')
        expect(clampedGridEl.classes()).toContain('md:grid-cols-6')
        expect(clampedGridEl.classes()).toContain('lg:grid-cols-6')
        clampedCol.unmount()
    })

    it('renders grid-row options in TablePagination and emits rows * items_per_row', async () => {
        const gridPagination: GridPaginationMeta = {
            items_per_row: 3,
            rows_per_page: 3,
            rows_per_page_options: [2, 3, 4],
            items_per_page: 9,
        }
        const payload = createTablePayload({
            schema: {
                name: 'grid_products',
                per_page_options: [10, 25, 50],
                default_per_page: 10,
            },
            state: { per_page: 9, mode: 'grid' },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 9,
                total: 36,
                last_page: 4,
                from: 1,
                to: 9,
                has_more: true,
                has_previous: false,
                grid_pagination: gridPagination,
            },
        })

        const wrapper = mount(TablePagination, {
            props: {
                meta: payload.meta,
                perPage: 9,
                schema: payload.schema,
            },
        })

        const select = wrapper.find<HTMLSelectElement>('#tabula-per-page-grid_products')
        expect(select.exists()).toBe(true)

        const options = select.findAll('option').map((option) => ({
            value: option.attributes('value'),
            text: option.text(),
        }))
        expect(options).toEqual([
            { value: '6', text: '2 (6 items)' },
            { value: '9', text: '3 (9 items)' },
            { value: '12', text: '4 (12 items)' },
        ])
        expect(select.element.value).toBe('9')

        await select.setValue('12')
        expect(wrapper.emitted('update:perPage')).toEqual([[12]])

        // Falls back to meta.grid_pagination.items_per_page when perPage prop is stale
        await wrapper.setProps({ perPage: 10 })
        expect(select.element.value).toBe('9')

        // Without grid_pagination, falls back to standard schema.per_page_options
        await wrapper.setProps({
            perPage: 10,
            meta: {
                ...payload.meta,
                per_page: 10,
                grid_pagination: null,
            },
        })
        expect(select.findAll('option').map((option) => option.text())).toEqual([
            '10',
            '25',
            '50',
        ])
        wrapper.unmount()
    })

    it('switches Table <-> Grid in useServerTable with clean per_page transitions and tab defaults', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                ...buildGridSchemaOverrides(),
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: { view_mode: 'table' } },
                    { key: 'gallery', label: 'Gallery', badge_tone: 'info', defaults: { view_mode: 'grid' } },
                ],
            },
            state: { page: 2, per_page: 10, mode: 'table' },
        })

        transport.setGetHandler((call) => ({
            ...payload,
            schema: null,
            state: call.state,
            meta: {
                ...payload.meta,
                per_page: call.state.per_page,
                grid_pagination:
                    call.state.mode === 'grid'
                        ? {
                              items_per_row: 4,
                              rows_per_page: Math.max(1, Math.ceil(call.state.per_page / 4)),
                              rows_per_page_options: [2, 3, 5],
                              items_per_page: call.state.per_page,
                          }
                        : null,
            },
        }))

        const { table } = createScopedTable(payload, {
            transport,
            syncUrl: false,
        })

        // Enter grid mode: sets per_page = 3 * 4 = 12, resets page = 1
        table.setViewMode('grid')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('grid')
        expect(table.queryState.value.per_page).toBe(12)
        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.cursor).toBeNull()
        expect(transport.getCalls.at(-1)?.state).toMatchObject({
            mode: 'grid',
            per_page: 12,
            page: 1,
        })
        expect(table.meta.value.grid_pagination).toEqual({
            items_per_row: 4,
            rows_per_page: 3,
            rows_per_page_options: [2, 3, 5],
            items_per_page: 12,
        })

        // Valid grid size is accepted; table-only size is rejected
        table.setPerPage(8)
        await flushPromises()
        expect(table.queryState.value.per_page).toBe(8)

        table.setPerPage(10)
        await flushPromises()
        expect(table.queryState.value.per_page).toBe(8)

        // TanStack table pageSize updater respects grid options
        table.table.setPageSize(20)
        await flushPromises()
        expect(table.queryState.value.per_page).toBe(20)

        // resetAll keeps grid default per_page (12), not table default (10)
        table.resetAll()
        await flushPromises()
        expect(table.queryState.value.mode).toBe('grid')
        expect(table.queryState.value.per_page).toBe(12)

        // Leaving grid resets to schema.default_per_page (10)
        table.setViewMode('table')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('table')
        expect(table.queryState.value.per_page).toBe(10)
        expect(table.queryState.value.page).toBe(1)

        // Tab defaults changing view_mode trigger the same clean transition
        table.setTab('gallery')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('grid')
        expect(table.queryState.value.per_page).toBe(12)

        table.setTab('all')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('table')
        expect(table.queryState.value.per_page).toBe(10)
    })

    it('synchronizes URL state, client preferences, Inertia params, and legacy grid fallback', async () => {
        const gridPayload = createTablePayload({
            schema: {
                ...buildGridSchemaOverrides(),
                preference_driver: 'client',
                url_param_prefix: null,
                schema_version: 1,
            },
            state: { mode: 'grid', per_page: 12 },
        })

        // URL serialization omits per_page at grid default (12) and serializes non-default (8)
        const defaultGridParams = serializeUrlQueryParams(gridPayload.state, gridPayload.schema)
        expect(defaultGridParams.get('mode')).toBe('grid')
        expect(defaultGridParams.has('per_page')).toBe(false)

        const twoRowParams = serializeUrlQueryParams(
            { ...gridPayload.state, per_page: 8 },
            gridPayload.schema,
        )
        expect(twoRowParams.get('mode')).toBe('grid')
        expect(twoRowParams.get('per_page')).toBe('8')

        expect(parseUrlQueryState('?mode=grid&per_page=8', gridPayload.schema, gridPayload.state).per_page).toBe(8)
        expect(parseUrlQueryState('?mode=grid&per_page=10', gridPayload.schema, gridPayload.state).per_page).toBe(12)
        expect(parseUrlQueryState('?mode=grid', gridPayload.schema, gridPayload.state).per_page).toBe(12)

        // Client preferences skip applying table per_page when active mode is grid
        // and do not overwrite table per_page with grid-only values
        const storageKey = 'tabula:catalog_grid:catalog_grid:v1'
        window.localStorage.setItem(
            storageKey,
            JSON.stringify({
                density: 'compact',
                per_page: 25,
                columns: { visible: ['id', 'name'], order: ['id', 'name'], pinned: { left: [], right: [] } },
            }),
        )

        const transport = createMockTransport()
        const wrapper = mount(DataTable, {
            props: {
                initial: gridPayload,
                transport,
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Mounted in grid mode: density hydrated to compact, but per_page stayed 12 (not 25)
        expect(wrapper.find('[data-tabula-table="catalog_grid"]').attributes('data-tabula-density')).toBe('compact')
        expect(transport.getCalls).toHaveLength(0)

        const storedAfterMount = JSON.parse(window.localStorage.getItem(storageKey) ?? '{}') as {
            per_page?: number
        }
        expect(storedAfterMount.per_page).toBe(25)

        // Changing grid rows-per-page in DataTable select emits grid item count and does not clobber stored table per_page
        transport.setGetHandler((call) => ({
            ...gridPayload,
            schema: null,
            state: call.state,
            meta: {
                ...gridPayload.meta,
                per_page: call.state.per_page,
                grid_pagination: {
                    items_per_row: 4,
                    rows_per_page: Math.max(1, Math.ceil(call.state.per_page / 4)),
                    rows_per_page_options: [2, 3, 5],
                    items_per_page: call.state.per_page,
                },
            },
        }))
        const gridSelect = wrapper.find<HTMLSelectElement>('#tabula-per-page-catalog_grid')
        await wrapper.setProps({
            initial: {
                ...gridPayload,
                meta: {
                    ...gridPayload.meta,
                    per_page: 12,
                    grid_pagination: {
                        items_per_row: 4,
                        rows_per_page: 3,
                        rows_per_page_options: [2, 3, 5],
                        items_per_page: 12,
                    },
                },
            },
        })
        await flushPromises()
        expect(gridSelect.findAll('option').map((opt) => opt.text())).toEqual([
            '2 (8 items)',
            '3 (12 items)',
            '5 (20 items)',
        ])
        await gridSelect.setValue('8')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.per_page).toBe(8)
        const storedAfterGridChange = JSON.parse(window.localStorage.getItem(storageKey) ?? '{}') as {
            per_page?: number
        }
        expect(storedAfterGridChange.per_page).toBe(25)

        // Inertia transport omits per_page when equal to grid default (12) and sends non-default (8)
        const inertiaBase = createTablePayload({
            schema: {
                ...buildGridSchemaOverrides(),
                transport: 'inertia',
                inertia_prop: 'catalogGrid',
                url_param_prefix: null,
            },
            endpoints: { page: '/catalog' },
            state: { mode: 'table', per_page: 10 },
        })
        const queryState = ref<TableQueryState>({ ...inertiaBase.state })
        const schemaHash = ref(inertiaBase.schema_hash)
        const inertiaTransport = createInertiaTransport()
        const Host = defineComponent({
            setup() {
                inertiaTransport.connect({
                    initial: inertiaBase,
                    queryState,
                    schema: computed(() => inertiaBase.schema),
                    endpoints: computed(() => inertiaBase.endpoints),
                    schemaHash,
                    httpClient: createDefaultHttpClient(),
                })
                return () => null
            },
        })
        const inertiaHost = mount(Host)
        queryState.value = { ...queryState.value, mode: 'grid', per_page: 12 }
        await nextTick()
        expect(mockInertiaRouter.get).toHaveBeenLastCalledWith(
            '/catalog',
            { mode: 'grid' },
            expect.objectContaining({ only: ['catalogGrid'] }),
        )

        queryState.value = { ...queryState.value, mode: 'grid', per_page: 8 }
        await nextTick()
        expect(mockInertiaRouter.get).toHaveBeenLastCalledWith(
            '/catalog',
            { mode: 'grid', per_page: 8 },
            expect.objectContaining({ only: ['catalogGrid'] }),
        )

        // Legacy GridView fixture without grid pagination config preserves schema.per_page_options fallback
        const legacyPayload = createTablePayload({
            schema: {
                default_per_page: 15,
                per_page_options: [10, 15, 25],
                view_modes: [
                    {
                        key: 'grid',
                        label: 'Grid',
                        icon: 'layoutGrid',
                        component: 'tabula:view-grid',
                        default: false,
                        props: { columns: { sm: 1, md: 2, lg: 3 } },
                    },
                ],
            },
        })
        expect(resolveModePerPageConfig(legacyPayload.schema, 'grid')).toEqual({
            isGrid: false,
            allowed: [10, 15, 25],
            defaultPerPage: 15,
        })

        wrapper.unmount()
        inertiaHost.unmount()
    })

    it('transitions per_page cleanly in applyView() across table, grid, tab-bound, and stale views', async () => {
        const transport = createMockTransport()
        const createView = (
            id: string,
            state: SavedViewSchema['state'],
            isPreset = false,
        ): SavedViewSchema => ({
            id,
            name: id,
            group: null,
            is_preset: isPreset,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: !isPreset,
            state,
        })

        const payload = createTablePayload({
            schema: {
                ...buildGridSchemaOverrides(),
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: { view_mode: 'table' } },
                    { key: 'gallery', label: 'Gallery', badge_tone: 'info', defaults: { view_mode: 'grid' } },
                ],
            },
            state: { page: 2, per_page: 10, mode: 'table', tab: 'all' },
            dynamic: {
                views: [
                    createView('preset_grid', { mode: 'grid' }, true),
                    createView('saved_grid_8', { mode: 'grid', per_page: 8 }),
                    createView('preset_table', { mode: 'table' }, true),
                    createView('stale_grid_10', { mode: 'grid', per_page: 10 }),
                    createView('tab_gallery', { tab: 'gallery' }),
                    createView('filter_only', { filters: { status: 'active' } }),
                ],
            },
        })

        transport.setGetHandler((call) => ({
            ...payload,
            schema: null,
            state: call.state,
            meta: {
                ...payload.meta,
                per_page: call.state.per_page,
                grid_pagination:
                    call.state.mode === 'grid'
                        ? {
                              items_per_row: 4,
                              rows_per_page: Math.max(1, Math.ceil(call.state.per_page / 4)),
                              rows_per_page_options: [2, 3, 5],
                              items_per_page: call.state.per_page,
                          }
                        : null,
            },
        }))

        const { table } = createScopedTable(payload, {
            transport,
            syncUrl: false,
        })

        // Preset switching table -> grid without explicit per_page resets to grid default (12)
        table.applyView('preset_grid')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'preset_grid',
            mode: 'grid',
            per_page: 12,
            page: 1,
            cursor: null,
        })
        expect(transport.getCalls.at(-1)?.state.per_page).toBe(12)

        // Saved view with explicit valid grid per_page preserves 8
        table.applyView('saved_grid_8')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'saved_grid_8',
            mode: 'grid',
            per_page: 8,
        })

        // Staying in grid mode without mode/per_page keeps valid grid per_page (8)
        table.applyView('filter_only')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'filter_only',
            mode: 'grid',
            per_page: 8,
        })

        // Preset switching grid -> table without explicit per_page resets to table default (10)
        table.applyView('preset_table')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'preset_table',
            mode: 'table',
            per_page: 10,
        })
        expect(transport.getCalls.at(-1)?.state.per_page).toBe(10)

        // Stale view with incompatible table per_page (10) in grid mode clamps to grid default (12)
        table.applyView('stale_grid_10')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'stale_grid_10',
            mode: 'grid',
            per_page: 12,
        })

        // Tab-bound view without explicit mode resolves mode from tab defaults and resets per_page cleanly
        table.applyView('preset_table')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('table')

        table.applyView('tab_gallery')
        await flushPromises()
        expect(table.queryState.value).toMatchObject({
            view: 'tab_gallery',
            tab: 'gallery',
            mode: 'grid',
            per_page: 12,
        })
    })

    it('derives grid mode and validates grid per_page from tab defaults in parseUrlQueryState() and popstate', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                ...buildGridSchemaOverrides(),
                url_param_prefix: null,
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: { view_mode: 'table' } },
                    { key: 'gallery', label: 'Gallery', badge_tone: 'info', defaults: { view_mode: 'grid' } },
                ],
            },
            state: { mode: 'table', per_page: 10, tab: 'all' },
        })

        const tabGrid8 = parseUrlQueryState('?tab=gallery&per_page=8', payload.schema, payload.state)
        expect(tabGrid8).toMatchObject({ tab: 'gallery', mode: 'grid', per_page: 8 })

        const tabGrid12 = parseUrlQueryState('?tab=gallery&per_page=12', payload.schema, payload.state)
        expect(tabGrid12).toMatchObject({ tab: 'gallery', mode: 'grid', per_page: 12 })

        const tabGridInvalid = parseUrlQueryState('?tab=gallery&per_page=10', payload.schema, payload.state)
        expect(tabGridInvalid).toMatchObject({ tab: 'gallery', mode: 'grid', per_page: 12 })

        const explicitOverride = parseUrlQueryState(
            '?tab=gallery&mode=table&per_page=25',
            payload.schema,
            payload.state,
        )
        expect(explicitOverride).toMatchObject({ tab: 'gallery', mode: 'table', per_page: 25 })

        const { table } = createScopedTable(payload, {
            transport,
            syncUrl: true,
        })
        window.history.replaceState(null, '', '/?tab=gallery&per_page=8')
        window.dispatchEvent(new PopStateEvent('popstate'))
        await flushPromises()

        expect(table.queryState.value).toMatchObject({
            tab: 'gallery',
            mode: 'grid',
            per_page: 8,
        })
    })
})

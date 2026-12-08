import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { ActionSchema, GroupActionSchema, TableDensity } from '../../resources/js/types/schema'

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

function makeLeafAction(
    key: string,
    label: string,
    overrides: Partial<Extract<ActionSchema, { type: 'function' }>> = {},
): Extract<ActionSchema, { type: 'function' }> {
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
        ...overrides,
    }
}

function makeGroupAction(
    key: string,
    label: string,
    actions: ActionSchema[],
    overrides: Partial<Omit<GroupActionSchema, 'key' | 'label' | 'type' | 'actions'>> = {},
): GroupActionSchema {
    return {
        key,
        label,
        icon: null,
        type: 'group',
        variant: 'secondary',
        confirm: null,
        fields: [],
        actions,
        ...overrides,
    }
}

function getPxClasses(classes: readonly string[]): string[] {
    return classes.filter((cls) => /^px-/.test(cls))
}

function getPyClasses(classes: readonly string[]): string[] {
    return classes.filter((cls) => /^py-/.test(cls))
}

async function selectToolbarDensity(
    wrapper: ReturnType<typeof mount>,
    mode: TableDensity,
): Promise<void> {
    const group = wrapper.find('[aria-label="Table density"]')
    const button = group.findAll('button').find((btn) => btn.text().trim().toLowerCase() === mode)
    expect(button).toBeDefined()
    await button!.trigger('click')
    await flushPromises()
}

describe('Table density consistency across headers, filters, groups, body, and summary footer', () => {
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

    it('updates root attribute, thead headers, sort buttons, header filter rows, group headers, body utility/action cells, expanded detail, and tfoot across compact, comfortable, and spacious', async () => {
        const transport = createMockTransport()
        transport.enqueueRowDetailsResponse({
            row_key: 'r1',
            heading: 'Order R1 Details',
            sections: [
                {
                    key: 'summary',
                    title: 'Summary',
                    type: 'key_value',
                    data: { Reference: 'ORD-001' },
                },
            ],
            actions: [],
        })

        const payload = createTablePayload({
            schema: {
                name: 'density_orders',
                default_density: 'comfortable',
                filter_layout: 'header_row',
                group_by_options: [{ key: 'status', label: 'Status' }],
                capabilities: {
                    reorderable: true,
                    row_pinning: true,
                    row_selection: true,
                    row_expanding: true,
                    density_toggle: true,
                    column_visibility: true,
                },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: false,
                    mode: 'lazy',
                },
                row_actions: [
                    makeLeafAction('edit', 'Edit'),
                    makeGroupAction('more', 'More', [makeLeafAction('archive', 'Archive')]),
                ],
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Order', sortable: true }),
                createColumnSchema({ key: 'status', label: 'Status', sortable: false }),
                createColumnSchema({ key: 'amount', label: 'Amount', sortable: true, align: 'right' }),
            ],
            filters: [
                createFilterSchema({
                    key: 'name',
                    label: 'Order',
                    type: 'select',
                    options: [{ value: 'ORD-001', label: 'ORD-001' }],
                }),
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'boolean',
                }),
                createFilterSchema({
                    key: 'unmapped_extra',
                    label: 'Extra Filter',
                    type: 'select',
                    options: [{ value: 'yes', label: 'Yes' }],
                }),
            ],
            rows: [
                createTableRow({ _key: 'r1', cells: { name: 'ORD-001', status: 'pending', amount: 1500 } }),
                createTableRow({ _key: 'r2', cells: { name: 'ORD-002', status: 'paid', amount: 2500 } }),
            ],
            groups: [
                {
                    key: 'pending',
                    label: 'Pending',
                    count: 1,
                    summaries: {
                        amount: [{ key: 'sum', label: 'Subtotal', value: 1500, scope: 'filtered' }],
                    },
                },
                {
                    key: 'paid',
                    label: 'Paid',
                    count: 1,
                    subtotals: { amount: 2500 },
                },
            ],
            summaries: {
                amount: [{ key: 'sum', label: 'Total', value: 4000, scope: 'filtered' }],
            },
            state: {
                group_by: 'status',
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-expand-btn="r1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const expectedByDensity: Record<
            TableDensity,
            {
                dataPx: string
                headerPy: string
                headerText11: boolean
                utilityPx: string
                utilityHeaderPy: string
                selectionPx: string
                sortMinH: string
                filterDataPx: string
                filterDataPy: string
                filterUtilityPy: string
                unmappedFilterPx: string
                unmappedFilterPy: string
                compactFilterMinH: string
                groupDataPx: string
                groupPy: string
                cellPy: string
                utilityBtnSize: string
                dragHandleSize: string
                actionBtnClasses: string[]
                actionGroupGap: string
                actionMenuItemClasses: string[]
                expandedClasses: string[]
                summaryPy: string
            }
        > = {
            comfortable: {
                dataPx: 'px-4',
                headerPy: 'py-3',
                headerText11: false,
                utilityPx: 'px-2',
                utilityHeaderPy: 'py-3',
                selectionPx: 'px-3',
                sortMinH: 'min-h-9',
                filterDataPx: 'px-3',
                filterDataPy: 'py-2',
                filterUtilityPy: 'py-2',
                unmappedFilterPx: 'px-4',
                unmappedFilterPy: 'py-2',
                compactFilterMinH: 'min-h-9',
                groupDataPx: 'px-4',
                groupPy: 'py-2',
                cellPy: 'py-3',
                utilityBtnSize: 'min-h-7',
                dragHandleSize: 'min-h-7',
                actionBtnClasses: ['min-h-7', 'min-w-7', 'px-2', 'py-1', 'text-xs'],
                actionGroupGap: 'gap-1.5',
                actionMenuItemClasses: ['px-3', 'py-1.5'],
                expandedClasses: ['p-4', 'sm:p-5'],
                summaryPy: 'py-2.5',
            },
            compact: {
                dataPx: 'px-3',
                headerPy: 'py-1.5',
                headerText11: true,
                utilityPx: 'px-1.5',
                utilityHeaderPy: 'py-1.5',
                selectionPx: 'px-2',
                sortMinH: 'min-h-6',
                filterDataPx: 'px-3',
                filterDataPy: 'py-1',
                filterUtilityPy: 'py-1',
                unmappedFilterPx: 'px-3',
                unmappedFilterPy: 'py-1',
                compactFilterMinH: 'min-h-7',
                groupDataPx: 'px-3',
                groupPy: 'py-1',
                cellPy: 'py-1.5',
                utilityBtnSize: 'min-h-6',
                dragHandleSize: 'min-h-6',
                actionBtnClasses: ['min-h-6', 'min-w-6', 'px-1.5', 'py-0.5', 'text-xs'],
                actionGroupGap: 'gap-1',
                actionMenuItemClasses: ['px-2', 'py-1'],
                expandedClasses: ['p-2.5', 'sm:p-3'],
                summaryPy: 'py-1.5',
            },
            spacious: {
                dataPx: 'px-5',
                headerPy: 'py-4',
                headerText11: false,
                utilityPx: 'px-3',
                utilityHeaderPy: 'py-4',
                selectionPx: 'px-4',
                sortMinH: 'min-h-10',
                filterDataPx: 'px-5',
                filterDataPy: 'py-3',
                filterUtilityPy: 'py-3',
                unmappedFilterPx: 'px-5',
                unmappedFilterPy: 'py-3',
                compactFilterMinH: 'min-h-10',
                groupDataPx: 'px-5',
                groupPy: 'py-3',
                cellPy: 'py-4',
                utilityBtnSize: 'min-h-8',
                dragHandleSize: 'min-h-8',
                actionBtnClasses: ['min-h-8', 'min-w-8', 'px-2.5', 'py-1.5', 'text-xs'],
                actionGroupGap: 'gap-2',
                actionMenuItemClasses: ['px-3.5', 'py-2'],
                expandedClasses: ['p-5', 'sm:p-6'],
                summaryPy: 'py-3.5',
            },
        }

        async function assertMode(mode: TableDensity): Promise<void> {
            const spec = expectedByDensity[mode]
            const section = wrapper.find('[data-tabula-table="density_orders"]')
            expect(section.attributes('data-tabula-density')).toBe(mode)

            // Main header row: [reorder, pin, selection, expand, name, status, amount, row-actions]
            const mainHeaderRow = wrapper.find('thead tr')
            const mainThs = mainHeaderRow.findAll('th')
            expect(mainThs).toHaveLength(8)

            for (const utilityIdx of [0, 1, 3]) {
                const th = mainThs[utilityIdx]!
                expect(getPxClasses(th.classes())).toEqual([spec.utilityPx])
                expect(getPyClasses(th.classes())).toEqual([spec.utilityHeaderPy])
                expect(th.classes().includes('text-[11px]')).toBe(spec.headerText11)
            }

            const selectionTh = mainThs[2]!
            expect(getPxClasses(selectionTh.classes())).toEqual([spec.selectionPx])
            expect(getPyClasses(selectionTh.classes())).toEqual([spec.utilityHeaderPy])
            expect(selectionTh.classes().includes('text-[11px]')).toBe(spec.headerText11)

            for (const dataIdx of [4, 5, 6, 7]) {
                const th = mainThs[dataIdx]!
                expect(getPxClasses(th.classes())).toEqual([spec.dataPx])
                expect(getPyClasses(th.classes())).toEqual([spec.headerPy])
                expect(th.classes().includes('text-[11px]')).toBe(spec.headerText11)
            }

            const sortButtons = mainHeaderRow.findAll('th button')
            expect(sortButtons).toHaveLength(2)
            for (const btn of sortButtons) {
                expect(btn.classes()).toContain(spec.sortMinH)
            }

            // Header filter row: [reorder, pin, selection, expand, name, status, amount, row-actions]
            const filterRow = wrapper.find('[data-tabula-filter-header-row]')
            const filterThs = filterRow.findAll('th')
            expect(filterThs).toHaveLength(8)
            for (const utilityIdx of [0, 1, 3]) {
                expect(getPxClasses(filterThs[utilityIdx]!.classes())).toEqual([spec.utilityPx])
                expect(getPyClasses(filterThs[utilityIdx]!.classes())).toEqual([spec.filterUtilityPy])
            }
            expect(getPxClasses(filterThs[2]!.classes())).toEqual([spec.selectionPx])
            expect(getPyClasses(filterThs[2]!.classes())).toEqual([spec.filterUtilityPy])
            for (const dataIdx of [4, 5, 6, 7]) {
                expect(getPxClasses(filterThs[dataIdx]!.classes())).toEqual([spec.filterDataPx])
                expect(getPyClasses(filterThs[dataIdx]!.classes())).toEqual([spec.filterDataPy])
            }

            // Compact filter controls inside mapped header filter row scale with density
            const compactSelects = filterRow.findAll('select')
            expect(compactSelects).toHaveLength(2)
            for (const sel of compactSelects) {
                expect(sel.classes()).toContain(spec.compactFilterMinH)
            }

            // Unmapped header filter extra row keeps non-compact control height min-h-9
            const extraFilterRow = wrapper.find('[data-tabula-filter-header-extra]')
            const extraTh = extraFilterRow.find('th')
            expect(getPxClasses(extraTh.classes())).toEqual([spec.unmappedFilterPx])
            expect(getPyClasses(extraTh.classes())).toEqual([spec.unmappedFilterPy])
            expect(extraFilterRow.find('select').classes()).toContain('min-h-9')

            // Group header row
            const groupHeader = wrapper.find('[data-tabula-group-header="pending"]')
            const groupThs = groupHeader.findAll('th')
            expect(groupThs).toHaveLength(5)
            for (const utilityIdx of [0, 1, 3]) {
                expect(getPxClasses(groupThs[utilityIdx]!.classes())).toEqual([spec.utilityPx])
                expect(getPyClasses(groupThs[utilityIdx]!.classes())).toEqual([spec.groupPy])
            }
            expect(getPxClasses(groupThs[2]!.classes())).toEqual([spec.selectionPx])
            expect(getPyClasses(groupThs[2]!.classes())).toEqual([spec.groupPy])
            expect(getPxClasses(groupThs[4]!.classes())).toEqual([spec.groupDataPx])
            expect(getPyClasses(groupThs[4]!.classes())).toEqual([spec.groupPy])
            for (const groupTd of groupHeader.findAll('td')) {
                expect(getPxClasses(groupTd.classes())).toEqual([spec.groupDataPx])
                expect(getPyClasses(groupTd.classes())).toEqual([spec.groupPy])
            }

            // Body cells (no conflicting px-* classes!)
            const row = wrapper.find('[data-tabula-row="r1"]')
            const reorderTd = row.find('[data-tabula-reorder-cell]')
            const pinTd = row.find('[data-tabula-pin-cell]')
            const selectTd = row.find('[data-tabula-select-cell]')
            const expandTd = row.find('[data-tabula-expand-cell]')
            const dataTds = row.findAll('[data-tabula-cell]')
            const actionsTd = row.find('[data-tabula-row-actions]')

            for (const utilTd of [reorderTd, pinTd, expandTd]) {
                expect(getPxClasses(utilTd.classes())).toEqual([spec.utilityPx])
                expect(getPyClasses(utilTd.classes())).toEqual([spec.cellPy])
            }
            expect(getPxClasses(selectTd.classes())).toEqual([spec.selectionPx])
            expect(getPyClasses(selectTd.classes())).toEqual([spec.cellPy])

            for (const td of [...dataTds, actionsTd]) {
                expect(getPxClasses(td.classes())).toEqual([spec.dataPx])
                expect(getPyClasses(td.classes())).toEqual([spec.cellPy])
            }

            const dragHandle = row.find('[data-tabula-drag-handle="r1"]')
            expect(dragHandle.classes()).toContain(spec.dragHandleSize)
            expect(dragHandle.classes()).toContain('min-w-6')

            const pinBtn = row.find('[data-tabula-pin-btn="r1"]')
            const expandBtn = row.find('[data-tabula-expand-btn="r1"]')
            expect(pinBtn.classes()).toContain(spec.utilityBtnSize)
            expect(expandBtn.classes()).toContain(spec.utilityBtnSize)

            // Row action buttons, group gap, and menu item padding
            const actionContainer = actionsTd.find(':scope > div')
            expect(actionContainer.classes()).toContain(spec.actionGroupGap)

            const editBtn = actionsTd.find('[data-tabula-action="edit"]')
            const moreTrigger = actionsTd.find('[data-tabula-action="more"]')
            for (const btn of [editBtn, moreTrigger]) {
                for (const cls of spec.actionBtnClasses) {
                    expect(btn.classes()).toContain(cls)
                }
            }

            await moreTrigger.trigger('click')
            const menuItem = actionsTd.find('[role="menu"] [role="menuitem"]')
            for (const cls of spec.actionMenuItemClasses) {
                expect(menuItem.classes()).toContain(cls)
            }
            await moreTrigger.trigger('click')

            // Inline expanded row detail padding
            const expandedTd = wrapper.find('[data-tabula-expanded-row="r1"] > td')
            for (const cls of spec.expandedClasses) {
                expect(expandedTd.classes()).toContain(cls)
            }

            // Summary footer (tfoot)
            const tfoot = wrapper.find('[data-tabula-tfoot]')
            const tfootTds = tfoot.findAll('tr td')
            expect(tfootTds).toHaveLength(8)
            for (const utilityIdx of [0, 1, 3]) {
                expect(getPxClasses(tfootTds[utilityIdx]!.classes())).toEqual([spec.utilityPx])
                expect(getPyClasses(tfootTds[utilityIdx]!.classes())).toEqual([spec.summaryPy])
            }
            expect(getPxClasses(tfootTds[2]!.classes())).toEqual([spec.selectionPx])
            expect(getPyClasses(tfootTds[2]!.classes())).toEqual([spec.summaryPy])
            for (const dataIdx of [4, 5, 6, 7]) {
                expect(getPxClasses(tfootTds[dataIdx]!.classes())).toEqual([spec.dataPx])
                expect(getPyClasses(tfootTds[dataIdx]!.classes())).toEqual([spec.summaryPy])
            }
        }

        // Initial comfortable density
        await assertMode('comfortable')

        // Switch to compact via toolbar density buttons
        await selectToolbarDensity(wrapper, 'compact')
        await assertMode('compact')

        // Switch to spacious via column customizer density option
        await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-density-option="spacious"]').trigger('click')
        await flushPromises()
        await assertMode('spacious')

        wrapper.unmount()
    })

    it('scales row_actions_menu triggers/items and all compact TableFilters control types while leaving non-compact toolbar/sidebar controls at min-h-9', async () => {
        const transport = createMockTransport()
        const headerFilterPayload = createTablePayload({
            schema: {
                name: 'filter_controls_table',
                default_density: 'compact',
                filter_layout: 'header_row',
                capabilities: {
                    density_toggle: true,
                },
                row_actions_menu: {
                    enabled: true,
                    trigger_style: 'button',
                    label: 'Actions',
                },
                row_actions: [makeLeafAction('open', 'Open')],
            },
            columns: [
                createColumnSchema({ key: 'combo', label: 'Combo' }),
                createColumnSchema({ key: 'sel', label: 'Select' }),
                createColumnSchema({ key: 'multi', label: 'Multi' }),
                createColumnSchema({ key: 'flag', label: 'Boolean' }),
                createColumnSchema({ key: 'trashed', label: 'Trashed' }),
                createColumnSchema({ key: 'dates', label: 'Dates' }),
                createColumnSchema({ key: 'nums', label: 'Numbers' }),
                createColumnSchema({ key: 'rel', label: 'Relation' }),
            ],
            filters: [
                createFilterSchema({
                    key: 'combo',
                    label: 'Combo',
                    type: 'select',
                    searchable: true,
                    options: [{ value: 'a', label: 'Alpha' }],
                }),
                createFilterSchema({
                    key: 'sel',
                    label: 'Select',
                    type: 'select',
                    options: [{ value: 'b', label: 'Beta' }],
                }),
                createFilterSchema({
                    key: 'multi',
                    label: 'Multi',
                    type: 'multi_select',
                    options: [{ value: 'm1', label: 'M1' }],
                }),
                createFilterSchema({ key: 'flag', label: 'Boolean', type: 'boolean' }),
                createFilterSchema({ key: 'trashed', label: 'Trashed', type: 'trashed' }),
                createFilterSchema({ key: 'dates', label: 'Dates', type: 'date_range' }),
                createFilterSchema({ key: 'nums', label: 'Numbers', type: 'number_range' }),
                createFilterSchema({ key: 'rel', label: 'Relation', type: 'has_relation' }),
            ],
            state: {
                filters: {
                    rel: { op: 'gte', count: 2 },
                },
            },
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: {
                        combo: 'a',
                        sel: 'b',
                        multi: 'm1',
                        flag: true,
                        trashed: '',
                        dates: '2026-01-01',
                        nums: 10,
                        rel: 2,
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: headerFilterPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        async function expectControlsHeight(expectedHeight: string, menuTriggerClasses: string[], menuItemClasses: string[]) {
            const filterRow = wrapper.find('[data-tabula-filter-header-row]')
            const controls = [
                filterRow.find('[data-tabula-filter-search="combo"]'),
                filterRow.find('[data-tabula-filter="sel"] select'),
                filterRow.find('[data-tabula-filter="multi"] button'),
                filterRow.find('[data-tabula-filter="flag"] select'),
                filterRow.find('[data-tabula-filter="trashed"] select'),
                ...filterRow.findAll('[data-tabula-filter="dates"] input'),
                ...filterRow.findAll('[data-tabula-filter="nums"] input'),
                filterRow.find('[data-tabula-filter="rel"] select'),
                filterRow.find('[data-tabula-filter="rel"] input'),
            ]
            expect(controls).toHaveLength(11)
            for (const ctrl of controls) {
                expect(ctrl.classes()).toContain(expectedHeight)
            }

            const menuTrigger = wrapper.find('[data-tabula-row-actions-menu="r1"]')
            for (const cls of menuTriggerClasses) {
                expect(menuTrigger.classes()).toContain(cls)
            }
            await menuTrigger.trigger('click')
            const menuItem = wrapper.find('[data-tabula-row="r1"] [role="menu"] [role="menuitem"]')
            for (const cls of menuItemClasses) {
                expect(menuItem.classes()).toContain(cls)
            }
            await menuTrigger.trigger('click')
        }

        await expectControlsHeight('min-h-7', ['min-h-6', 'min-w-6', 'px-1.5', 'py-0.5', 'text-xs'], ['px-2', 'py-1'])

        await selectToolbarDensity(wrapper, 'comfortable')
        await expectControlsHeight('min-h-9', ['min-h-7', 'min-w-7', 'px-2', 'py-1', 'text-xs'], ['px-3', 'py-1.5'])

        await selectToolbarDensity(wrapper, 'spacious')
        await expectControlsHeight('min-h-10', ['min-h-8', 'min-w-8', 'px-2.5', 'py-1.5', 'text-xs'], ['px-3.5', 'py-2'])

        wrapper.unmount()

        // Sidebar non-compact filters stay min-h-9 regardless of density
        const sidebarPayload = createTablePayload({
            schema: {
                name: 'sidebar_filters_table',
                default_density: 'compact',
                filter_layout: 'sidebar',
                capabilities: { density_toggle: true },
            },
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'open', label: 'Open' }],
                }),
            ],
        })
        const sidebarWrapper = mount(DataTable, {
            props: { initial: sidebarPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(sidebarWrapper.find('[data-tabula-filter-sidebar] select').classes()).toContain('min-h-9')
        await selectToolbarDensity(sidebarWrapper, 'spacious')
        expect(sidebarWrapper.find('[data-tabula-filter-sidebar] select').classes()).toContain('min-h-9')
        sidebarWrapper.unmount()
    })

    it('preserves ultra-tight minimal theme classes across headers, filters, groups, body, and tfoot even when density changes', async () => {
        const transport = createMockTransport()
        transport.enqueueRowDetailsResponse({
            row_key: 'm1',
            heading: 'Minimal Detail',
            sections: [{ key: 'kv', type: 'key_value', data: { Code: 'M-1' } }],
            actions: [],
        })

        const payload = createTablePayload({
            schema: {
                name: 'minimal_density_table',
                theme: 'minimal',
                default_density: 'spacious',
                filter_layout: 'header_row',
                group_by_options: [{ key: 'status', label: 'Status' }],
                capabilities: {
                    reorderable: true,
                    row_pinning: true,
                    row_selection: true,
                    row_expanding: true,
                    density_toggle: true,
                },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: false,
                    mode: 'lazy',
                },
                row_actions: [makeLeafAction('open', 'Open')],
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Order', sortable: true }),
                createColumnSchema({ key: 'status', label: 'Status' }),
            ],
            filters: [
                createFilterSchema({
                    key: 'name',
                    label: 'Order',
                    type: 'select',
                    options: [{ value: 'ORD-1', label: 'ORD-1' }],
                }),
                createFilterSchema({
                    key: 'unmapped',
                    label: 'Unmapped',
                    type: 'boolean',
                }),
            ],
            rows: [createTableRow({ _key: 'm1', cells: { name: 'ORD-1', status: 'pending' } })],
            groups: [{ key: 'pending', label: 'Pending', count: 1 }],
            summaries: {
                name: [{ key: 'count', label: 'Count', value: 1, scope: 'filtered' }],
            },
            state: { group_by: 'status' },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-expand-btn="m1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        for (const mode of ['spacious', 'comfortable', 'compact'] as const) {
            await selectToolbarDensity(wrapper, mode)

            const section = wrapper.find('[data-tabula-table="minimal_density_table"]')
            expect(section.attributes('data-tabula-theme')).toBe('minimal')
            expect(section.attributes('data-tabula-density')).toBe(mode)

            // Main headers retain minimal padding and sort height
            for (const th of wrapper.find('thead tr').findAll('th')) {
                expect(th.classes()).toContain('px-1.5')
                expect(th.classes()).toContain('py-1')
                expect(th.classes()).toContain('text-[11px]')
                expect(th.classes()).not.toContain('px-4')
                expect(th.classes()).not.toContain('px-5')
            }
            expect(wrapper.find('thead tr th button').classes()).toContain('min-h-6')

            // Header filter row & compact input retain minimal sizing
            const filterRow = wrapper.find('[data-tabula-filter-header-row]')
            const filterThs = filterRow.findAll('th')
            expect(filterThs[0]!.classes()).toContain('px-1')
            expect(filterThs[2]!.classes()).toContain('px-1.5')
            expect(filterThs[4]!.classes()).toContain('px-1.5')
            expect(filterRow.find('select').classes()).toContain('min-h-7')
            expect(wrapper.find('[data-tabula-filter-header-extra] th').classes()).toContain('px-1.5')

            // Group header retains minimal padding
            const groupHdr = wrapper.find('[data-tabula-group-header="pending"]')
            expect(groupHdr.find('th').classes()).toContain('px-1')
            expect(groupHdr.find('td').classes()).toContain('px-1.5')
            expect(groupHdr.find('td').classes()).toContain('py-1')

            // Body cells & utility/action buttons retain minimal classes
            const row = wrapper.find('[data-tabula-row="m1"]')
            expect(row.find('[data-tabula-reorder-cell]').classes()).toContain('px-1')
            expect(row.find('[data-tabula-reorder-cell]').classes()).toContain('py-0.5')
            expect(row.find('[data-tabula-select-cell]').classes()).toContain('px-1.5')
            expect(row.find('[data-tabula-cell]').classes()).toContain('px-1.5')
            expect(row.find('[data-tabula-cell]').classes()).toContain('py-0.5')
            expect(row.find('[data-tabula-cell]').classes()).toContain('text-xs')
            expect(row.find('[data-tabula-cell]').classes()).toContain('leading-tight')
            expect(row.find('[data-tabula-pin-btn="m1"]').classes()).toContain('min-h-6')
            expect(row.find('[data-tabula-expand-btn="m1"]').classes()).toContain('min-h-6')
            expect(row.find('[data-tabula-action="open"]').classes()).toContain('min-h-6')
            expect(wrapper.find('[data-tabula-expanded-row="m1"] > td').classes()).toContain('p-2.5')

            // Summary footer retains minimal padding
            const tfootTds = wrapper.find('[data-tabula-tfoot]').findAll('td')
            expect(tfootTds[0]!.classes()).toContain('px-1')
            expect(tfootTds[0]!.classes()).toContain('py-1')
            expect(tfootTds[2]!.classes()).toContain('px-1.5')
            expect(tfootTds[4]!.classes()).toContain('px-1.5')
            expect(tfootTds[4]!.classes()).toContain('py-1')
        }

        wrapper.unmount()
    })
})

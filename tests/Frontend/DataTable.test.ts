import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TablePagination from '../../resources/js/components/TablePagination.vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    CellSlotProps,
    FilterSlotProps,
    HeaderSlotProps,
} from '../../resources/js/types/components'
import type { ActiveFilterChip } from '../../resources/js/types/state'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('DataTable & TablePagination', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders loading skeleton when initial is undefined and supports custom #loading slot', () => {
        const defaultWrapper = mount(DataTable, {
            props: {
                initial: undefined,
            },
        })
        expect(defaultWrapper.find('[role="status"][aria-busy="true"]').exists()).toBe(true)
        defaultWrapper.unmount()

        const customWrapper = mount(DataTable, {
            props: {
                initial: undefined,
            },
            slots: {
                loading: () => h('div', { class: 'custom-loader' }, 'Loading orders...'),
            },
        })
        expect(customWrapper.find('.custom-loader').text()).toBe('Loading orders...')
        customWrapper.unmount()
    })

    it('renders data hooks, ARIA sort/live region, search highlighting, and slot overrides', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                dir: 'ltr',
                capabilities: { highlight_search: true },
                search: {
                    placeholder: 'Search orders...',
                    debounce_ms: 150,
                    min_length: 1,
                    max_length: 100,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer', sortable: true, searchable: true }),
                createColumnSchema({ key: 'code', label: 'Code', sortable: false, searchable: false }),
                createColumnSchema({ key: 'status', label: 'Status', sortable: false, searchable: false }),
            ],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'paid', label: 'Paid' }],
                }),
            ],
            rows: [
                createTableRow({
                    _key: '1',
                    cells: { name: 'Alice Johnson', code: 'Alice-001', status: 'paid' },
                }),
            ],
            state: {
                search: 'Alice',
                filters: { status: 'paid' },
            },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
                total: 10000,
                total_is_estimate: false,
                total_capped: true,
                last_page: 667,
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
            },
            slots: {
                'header-code': ({ column }: HeaderSlotProps) =>
                    h('span', { class: 'custom-code-header' }, `Code:${column.label}`),
                'cell-status': ({ value }: CellSlotProps) =>
                    h('span', { class: 'custom-status-cell' }, `State(${String(value)})`),
                'filter-status': ({ value, setValue }: FilterSlotProps) =>
                    h(
                        'button',
                        {
                            type: 'button',
                            class: 'custom-status-filter',
                            onClick: () => setValue('open'),
                        },
                        `Filter:${String(value)}`,
                    ),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const section = wrapper.find('section[data-tabula-table="orders"]')
        expect(section.exists()).toBe(true)
        expect(section.attributes('dir')).toBe('ltr')
        expect(wrapper.find('[data-tabula-toolbar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-pagination]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-row="1"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-filter-chips]').exists()).toBe(true)

        const liveRegion = wrapper.find('[role="status"][aria-live="polite"]')
        expect(liveRegion.exists()).toBe(true)
        expect(liveRegion.text()).toBe('10000+ total results')

        expect(wrapper.find('.custom-code-header').text()).toBe('Code:Code')
        expect(wrapper.find('.custom-status-cell').text()).toBe('State(paid)')
        expect(wrapper.find('.custom-status-filter').text()).toBe('Filter:paid')

        const nameCell = wrapper.find('[data-tabula-cell="name"]')
        const codeCell = wrapper.find('[data-tabula-cell="code"]')
        expect(nameCell.findAll('mark')).toHaveLength(1)
        expect(nameCell.find('mark').text()).toBe('Alice')
        expect(codeCell.findAll('mark')).toHaveLength(0)

        const headers = wrapper.findAll('th')
        const firstHeader = headers[0]
        if (!firstHeader) {
            throw new Error('Expected first sortable column header.')
        }
        expect(firstHeader.attributes('aria-sort')).toBe('none')
        await firstHeader.find('button').trigger('click')
        await flushPromises()
        expect(firstHeader.attributes('aria-sort')).toBe('ascending')

        await wrapper.find('.custom-status-filter').trigger('click')
        await flushPromises()
        expect(transport.getCalls.some((call) => call.state.filters['status'] === 'open')).toBe(
            true,
        )

        wrapper.unmount()

        const chipsTransport = createMockTransport()
        const ChipsHost = defineComponent({
            setup() {
                return () =>
                    h(
                        DataTable,
                        {
                            initial: payload,
                            transport: chipsTransport,
                            options: { syncUrl: false },
                        },
                        {
                            'filter-chips': ({
                                chips,
                                clearAll,
                            }: {
                                chips: readonly ActiveFilterChip[]
                                clearAll: () => void
                            }) =>
                                h('div', { class: 'custom-chips-bar' }, [
                                    h('span', `Chips(${chips.length})`),
                                    h(
                                        'button',
                                        {
                                            type: 'button',
                                            class: 'custom-clear-chips',
                                            onClick: clearAll,
                                        },
                                        'Reset chips',
                                    ),
                                ]),
                        },
                    )
            },
        })

        const chipsWrapper = mount(ChipsHost)
        expect(chipsWrapper.find('.custom-chips-bar').text()).toContain('Chips(2)')
        await chipsWrapper.find('.custom-clear-chips').trigger('click')
        await flushPromises()
        expect(chipsWrapper.find('.custom-chips-bar').text()).toContain('Chips(0)')
        chipsWrapper.unmount()
    })

    it('renders Offset (exact, estimated, capped), Simple, Cursor, and Load-more pagination controls', async () => {
        const basePayload = createTablePayload({
            schema: { locale: 'en-US' },
        })

        const exactWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    total: 45,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 5,
                    from: 1,
                    to: 10,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            },
        })
        expect(exactWrapper.text()).toContain('Showing 1 to 10 of 45 results')
        expect(exactWrapper.text()).toContain('Page 1 of 5')
        expect(exactWrapper.find('button[aria-label="First"]').attributes('disabled')).toBeDefined()
        expect(exactWrapper.find('button[aria-label="Next"]').attributes('disabled')).toBeUndefined()
        await exactWrapper.find('button[aria-label="Next"]').trigger('click')
        expect(exactWrapper.emitted('nextPage')).toHaveLength(1)
        exactWrapper.unmount()

        const estimatedWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    total: 1250,
                    total_is_estimate: true,
                    total_capped: false,
                    last_page: 125,
                    from: 1,
                    to: 10,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            },
        })
        expect(estimatedWrapper.text()).toContain('Showing 1 to 10 of ~1,250 results')
        estimatedWrapper.unmount()

        const cappedWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    total: 10000,
                    total_is_estimate: false,
                    total_capped: true,
                    last_page: 1000,
                    from: 1,
                    to: 10,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            },
        })
        expect(cappedWrapper.text()).toContain('Showing 1 to 10 of 10,000+ results')
        cappedWrapper.unmount()

        const simpleWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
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
            },
        })
        expect(simpleWrapper.text()).toContain('Showing 11 to 20')
        expect(simpleWrapper.text()).toContain('Page 2')
        expect(simpleWrapper.find('button[aria-label="First"]').exists()).toBe(false)
        expect(simpleWrapper.find('button[aria-label="Last"]').exists()).toBe(false)
        simpleWrapper.unmount()

        const cursorWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
                meta: {
                    mode: 'cursor',
                    per_page: 10,
                    total: null,
                    next_cursor: 'c2',
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            },
        })
        expect(
            cursorWrapper.find('button[aria-label="Previous"]').attributes('disabled'),
        ).toBeDefined()
        expect(
            cursorWrapper.find('button[aria-label="Next"]').attributes('disabled'),
        ).toBeUndefined()
        cursorWrapper.unmount()

        const loadMoreWrapper = mount(TablePagination, {
            props: {
                schema: basePayload.schema,
                perPage: 10,
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: 'c2',
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            },
        })
        expect(loadMoreWrapper.find('button[aria-label="Next"]').text()).toContain('Load more')
        loadMoreWrapper.unmount()
    })

    it('renders error banner retry and empty state clear filters', async () => {
        const transport = createMockTransport()
        const initial = createTablePayload({
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'archived', label: 'Archived' }],
                }),
            ],
            rows: [],
            state: { filters: { status: 'archived' } },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
                total: 0,
                last_page: 1,
                from: null,
                to: null,
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial,
                transport,
                options: { syncUrl: false },
            },
        })

        expect(wrapper.text()).toContain('No matching records')
        const emptyClearBtn = wrapper
            .findAll('tbody button')
            .find((btn) => btn.text().includes('Clear filters'))
        if (!emptyClearBtn) {
            throw new Error('Expected Clear filters button inside empty state.')
        }

        transport.enqueueGetResponse(new Error('Failed to reach API'))
        await emptyClearBtn.trigger('click')
        await flushPromises()

        const alert = wrapper.find('[role="alert"]')
        expect(alert.exists()).toBe(true)
        expect(alert.text()).toContain('Failed to reach API')

        transport.enqueueGetResponse({
            ...initial,
            schema: null,
            data: [createTableRow({ _key: '9', cells: { id: 9, name: 'Recovered Row' } })],
            state: { ...initial.state, filters: {} },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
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

        await alert.find('button').trigger('click')
        await flushPromises()

        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="9"]').text()).toContain('Recovered Row')

        wrapper.unmount()
    })

    it('renders accessible search focus outline and 24x24px copyable TextCell target', () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                search: {
                    placeholder: 'Search items...',
                    debounce_ms: 150,
                    min_length: 1,
                    max_length: 100,
                },
            },
            columns: [
                createColumnSchema({
                    key: 'code',
                    label: 'Code',
                    component: { name: 'tabula:text', props: { copyable: true }, interactions: [] },
                }),
            ],
            rows: [
                createTableRow({
                    _key: '1',
                    cells: { code: 'ORD-001' },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
            },
        })

        const searchInput = wrapper.find('[data-tabula-toolbar] input[type="search"]')
        expect(searchInput.exists()).toBe(true)
        expect(searchInput.classes()).toContain('focus-visible:outline-2')
        expect(searchInput.classes()).toContain('focus-visible:outline-tabula-accent')
        expect(searchInput.classes()).toContain('focus-visible:outline-offset-0')
        expect(searchInput.classes()).not.toContain('focus:outline-none')

        const copyButton = wrapper.find('[data-tabula-cell="code"] button')
        expect(copyButton.exists()).toBe(true)
        expect(copyButton.classes()).toContain('min-h-6')
        expect(copyButton.classes()).toContain('min-w-6')
        expect(copyButton.classes()).toContain('justify-center')

        wrapper.unmount()
    })
})

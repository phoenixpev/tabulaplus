import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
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

describe('M4: details & sub-tables, tabs, async/cascading filters, ColumnGroups, summaries, LoadMore, smart polling, keyboard nav, mobile cards, RTL', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('expands inline rows with RowDetail sections, panel actions, retry recovery, and nested sub_tables via FetchTransport', async () => {
        const transport = createMockTransport()
        const TimelineBlock = defineComponent({
            name: 'OrderTimelineBlock',
            props: {
                stage: { type: String, required: true },
                row: { type: Object, required: true },
            },
            setup(props) {
                return () => h('div', { 'data-tabula-custom-detail-block': props.stage }, `Stage:${props.stage}`)
            },
        })

        const subPayload = createTablePayload({
            schema: { name: 'order_line_items' },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 'item_1', cells: { sku: 'SKU-500' } })],
            endpoints: {
                get: '/tabula/orders/scoped/tb_sc_1/get',
            },
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders_inline',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: false,
                    mode: 'lazy',
                },
            },
            columns: [createColumnSchema({ key: 'number', label: 'Order #' })],
            rows: [
                createTableRow({ _key: 'ord_1', cells: { number: 'ORD-001' } }),
                createTableRow({ _key: 'ord_2', cells: { number: 'ORD-002' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                components: { 'app:timeline': TimelineBlock },
                options: { syncUrl: false },
            },
        })

        // 1. Error recovery on first expand attempt
        transport.enqueueRowDetailsResponse(new Error('Detail lookup failed'))
        await wrapper.find('[data-tabula-expand-btn="ord_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-detail-error]').text()).toContain('Detail lookup failed')

        // 2. Retry succeeds with stats, key_value, custom component, panel action, and sub_table
        transport.enqueueRowDetailsResponse({
            row_key: 'ord_1',
            heading: 'Order ORD-001 Details',
            sections: [
                {
                    key: 'kpis',
                    type: 'stats',
                    data: { items: [{ label: 'Items', value: '4' }] },
                },
                {
                    key: 'summary',
                    title: 'Summary',
                    type: 'key_value',
                    data: { 'Customer Email': 'buyer@acme.test' },
                },
                {
                    key: 'timeline',
                    type: 'component',
                    data: { component: 'app:timeline', props: { stage: 'dispatched' } },
                },
                {
                    key: 'line_items',
                    title: 'Line Items',
                    type: 'sub_table',
                    data: { sub_table: 'line_items' },
                },
            ],
            actions: [
                {
                    key: 'resend',
                    label: 'Resend Receipt',
                    icon: null,
                    type: 'function',
                    variant: 'primary',
                    confirm: null,
                    fields: [],
                    route: null,
                    frontend: null,
                    modal: null,
                },
            ],
            sub_tables: {
                line_items: subPayload,
            },
        })

        await wrapper.find('[data-tabula-detail-retry]').trigger('click')
        await flushPromises()

        const expandedRow = wrapper.find('[data-tabula-expanded-row="ord_1"]')
        expect(expandedRow.exists()).toBe(true)
        expect(expandedRow.text()).toContain('Order ORD-001 Details')
        expect(expandedRow.text()).toContain('buyer@acme.test')
        expect(expandedRow.find('[data-tabula-custom-detail-block="dispatched"]').exists()).toBe(true)
        expect(expandedRow.find('[data-tabula-table="order_line_items"]').text()).toContain('SKU-500')

        // Panel action triggers scope: 'detail'
        await expandedRow.find('[data-tabula-detail-action="resend"]').trigger('click')
        await flushPromises()
        expect(
            transport.actionCalls.some(
                (call) =>
                    call.payload.scope === 'detail' &&
                    call.payload.action === 'resend' &&
                    call.payload.row_key === 'ord_1',
            ),
        ).toBe(true)

        // Accordion (allow_multiple: false) collapses ord_1 when expanding ord_2
        transport.enqueueRowDetailsResponse({
            row_key: 'ord_2',
            heading: 'Order ORD-002 Details',
            sections: [],
            actions: [],
        })
        await wrapper.find('[data-tabula-expand-btn="ord_2"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-expanded-row="ord_1"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-expanded-row="ord_2"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('opens TableSlideOverDrawer with Prev/Next navigation and closes on Escape', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders_drawer',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'slide_over',
                    drawer_width: 'xl',
                },
            },
            columns: [createColumnSchema({ key: 'number', label: 'Order #' })],
            rows: [
                createTableRow({ _key: 'r1', cells: { number: 'R1' } }),
                createTableRow({ _key: 'r2', cells: { number: 'R2' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        const expandTrigger = wrapper.find('[data-tabula-expand-btn="r1"]')
        ;(expandTrigger.element as HTMLElement).focus()
        expect(document.activeElement).toBe(expandTrigger.element)

        transport.enqueueRowDetailsResponse({
            row_key: 'r1',
            heading: 'Drawer Row 1',
            sections: [],
            actions: [],
        })
        await expandTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-slide-over-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.text()).toContain('Drawer Row 1')
        expect(drawer.find('[data-tabula-drawer-prev]').attributes('disabled')).toBeDefined()
        expect(drawer.element.contains(document.activeElement)).toBe(true)

        // Navigate Next -> fetches r2 details
        transport.enqueueRowDetailsResponse({
            row_key: 'r2',
            heading: 'Drawer Row 2',
            sections: [],
            actions: [],
        })
        await drawer.find('[data-tabula-drawer-next]').trigger('click')
        await flushPromises()
        expect(drawer.text()).toContain('Drawer Row 2')

        // Escape closes drawer and restores focus to trigger while keeping async drawer mounted
        await drawer.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(false)
        expect(document.activeElement).toBe(expandTrigger.element)

        wrapper.unmount()
    })

    it('renders TableTabsBar badges, applies tab defaults & resets_filters, and handles async dependsOn() cascading filters', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()

        const payload = createTablePayload({
            schema: {
                name: 'tabs_and_cascading',
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    {
                        key: 'open',
                        label: 'Open',
                        badge_tone: 'warning',
                        resets_filters: true,
                        defaults: {
                            sort: [{ column: 'created_at', direction: 'desc' }],
                        },
                    },
                ],
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name' }),
                createColumnSchema({ key: 'created_at', label: 'Created', sortable: true }),
            ],
            filters: [
                createFilterSchema({
                    key: 'country',
                    label: 'Country',
                    type: 'select',
                    options: [
                        { value: 'us', label: 'United States' },
                        { value: 'uk', label: 'United Kingdom' },
                    ],
                }),
                createFilterSchema({
                    key: 'city',
                    label: 'City',
                    type: 'select',
                    async: true,
                    searchable: true,
                    depends_on: 'country',
                    disabled_when_parent_empty: true,
                    clear_on_parent_change: true,
                }),
            ],
            dynamic: {
                tab_counts: { all: 40, open: 12 },
            },
            state: {
                page: 3,
                tab: 'all',
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await vi.dynamicImportSettled()
        await flushPromises()

        // Tabs & live badges
        const openTab = wrapper.find('[role="tab"][data-tabula-tab="open"]')
        expect(openTab.text()).toContain('12')

        // Dependent child async combobox starts disabled while parent country is empty
        const citySearch = wrapper.find<HTMLInputElement>('[data-tabula-filter-search="city"]')
        expect(citySearch.attributes('disabled')).toBeDefined()

        // Selecting parent enables child & typing fetches async options with depends param
        await wrapper.find('[data-tabula-filter="country"] select').setValue('us')
        await flushPromises()
        expect(citySearch.attributes('disabled')).toBeUndefined()

        transport.enqueueFilterOptionsResponse({
            options: [{ value: 'la', label: 'Los Angeles' }],
            has_more: true,
        })
        await citySearch.trigger('focus')
        await flushPromises()

        transport.enqueueFilterOptionsResponse({
            options: [{ value: 'nyc', label: 'New York' }],
            has_more: false,
        })
        await citySearch.setValue('New')
        vi.advanceTimersByTime(160)
        await flushPromises()

        expect(transport.filterOptionsCalls.length).toBeGreaterThanOrEqual(2)
        const latestOptsCall = transport.filterOptionsCalls.at(-1)
        expect(latestOptsCall?.params.q).toBe('New')
        expect(latestOptsCall?.params.depends?.['country']).toBe('us')
        await wrapper.find('[data-tabula-filter-option="city:nyc"]').trigger('click')
        await flushPromises()

        // Switching parent clears dependent child value (clear_on_parent_change)
        await wrapper.find('[data-tabula-filter="country"] select').setValue('uk')
        await flushPromises()
        const lastGet = transport.getCalls.at(-1)
        expect(lastGet?.state.filters['country']).toBe('uk')
        expect(lastGet?.state.filters['city']).toBeUndefined()

        // Switching tab to 'open' resets page to 1, clears filters (resets_filters), and applies tab sort defaults
        await openTab.trigger('click')
        await flushPromises()
        const afterTabGet = transport.getCalls.at(-1)
        expect(afterTabGet?.state.tab).toBe('open')
        expect(afterTabGet?.state.page).toBe(1)
        expect(afterTabGet?.state.filters).toEqual({})
        expect(afterTabGet?.state.sort).toEqual([{ column: 'created_at', direction: 'desc' }])

        wrapper.unmount()
    })

    it('renders ColumnGroup headers, batched tfoot summaries with groupByCurrency, and safe/guarded row _url clicks', async () => {
        const transport = createMockTransport()
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {})

        const payload = createTablePayload({
            schema: {
                name: 'grouped_ledger',
                capabilities: { column_resizing: true, column_visibility: true },
                column_groups: [
                    { key: 'party', label: 'Customer Info', columns: ['name', 'email'] },
                ],
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name', toggleable: true, resizable: true }),
                createColumnSchema({ key: 'email', label: 'Email', toggleable: true }),
                createColumnSchema({
                    key: 'amount',
                    label: 'Amount',
                    align: 'right',
                    component: { name: 'tabula:money', props: { currency: 'USD' }, interactions: [] },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'safe_row',
                    _tone: 'success',
                    _url: '/orders/safe_row',
                    cells: { name: 'Alice', email: 'a@test.com', amount: 12000 },
                }),
                createTableRow({
                    _key: 'xss_row',
                    _url: 'javascript:alert(1)',
                    cells: { name: 'Mallory', email: 'm@test.com', amount: 5000 },
                }),
            ],
            summaries: {
                amount: [
                    {
                        key: 'sum_by_currency',
                        label: 'Total',
                        value: { USD: 1240000, EUR: 320000 },
                        scope: 'filtered',
                    },
                ],
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Multi-level ColumnGroup header renders cleanly with colspan=2 + resize handle
        const groupHeader = wrapper.find('thead th[data-tabula-column-group="party"]')
        expect(groupHeader.exists()).toBe(true)
        expect(groupHeader.attributes('colspan')).toBe('2')
        expect(groupHeader.text()).toContain('Customer Info')
        expect(wrapper.find('[data-tabula-resize-handle="name"]').exists()).toBe(true)

        // Batched tfoot currency-grouped summary renders formatted USD & EUR totals
        const summaryCell = wrapper.find('tfoot [data-tabula-summary-cell="amount"]')
        expect(summaryCell.exists()).toBe(true)
        expect(summaryCell.text()).toContain('12,400')
        expect(summaryCell.text()).toContain('3,200')

        // Hiding both columns in group hides the empty group row cleanly
        await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-col-toggle="name"]').setValue(false)
        await wrapper.find('[data-tabula-col-toggle="email"]').setValue(false)
        await flushPromises()
        expect(wrapper.find('thead th[data-tabula-column-group="party"]').exists()).toBe(false)

        // Clickable _url navigation & interactive element guard & XSS guard
        await wrapper.find('[data-tabula-row="safe_row"]').trigger('click')
        expect(assignSpy).toHaveBeenCalledWith('/orders/safe_row')

        assignSpy.mockClear()
        await wrapper.find('[data-tabula-row="xss_row"]').trigger('click')
        expect(assignSpy).not.toHaveBeenCalled()

        wrapper.unmount()
    })

    it('appends rows in PaginationMode::LoadMore and resets cleanly on sort/filter change', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'activity_feed',
                pagination_mode: 'load_more',
            },
            columns: [createColumnSchema({ key: 'title', label: 'Event', sortable: true })],
            rows: [
                createTableRow({ _key: 'e1', cells: { title: 'Event 1' } }),
                createTableRow({ _key: 'e2', cells: { title: 'Event 2' } }),
            ],
            meta: {
                mode: 'load_more',
                per_page: 2,
                total: 4,
                next_cursor: 'cur_2',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.findAll('tbody tr[data-tabula-row]')).toHaveLength(2)

        transport.enqueueGetResponse({
            ...payload,
            schema: null,
            data: [
                createTableRow({ _key: 'e3', cells: { title: 'Event 3' } }),
                createTableRow({ _key: 'e4', cells: { title: 'Event 4' } }),
            ],
            meta: {
                mode: 'load_more',
                per_page: 2,
                total: 4,
                next_cursor: null,
                prev_cursor: 'cur_1',
                has_more: false,
                has_previous: true,
            },
            state: { ...payload.state, cursor: 'cur_2' },
        })

        await wrapper.find('[data-tabula-load-more="true"]').trigger('click')
        await flushPromises()

        const accumulated = wrapper.findAll('tbody tr[data-tabula-row]')
        expect(accumulated).toHaveLength(4)
        expect(accumulated.map((el) => el.attributes('data-tabula-row'))).toEqual([
            'e1',
            'e2',
            'e3',
            'e4',
        ])

        // Sorting resets accumulated rows and cursor
        transport.enqueueGetResponse({
            ...payload,
            schema: null,
            data: [createTableRow({ _key: 'e4', cells: { title: 'Event 4' } })],
            state: {
                ...payload.state,
                cursor: null,
                sort: [{ column: 'title', direction: 'asc' }],
            },
        })
        await wrapper.find('thead th button').trigger('click')
        await flushPromises()
        expect(wrapper.findAll('tbody tr[data-tabula-row]')).toHaveLength(1)

        wrapper.unmount()
    })

    it('pauses smart polling when document is hidden, overlay is open, or inline edit is active', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'live_jobs',
                poll_interval_ms: 1000,
                poll_include: [],
            },
            columns: [createColumnSchema({ key: 'name', label: 'Job' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Initial poll fires with include: []
        vi.advanceTimersByTime(1050)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.include).toEqual([])

        // Simulate document.hidden === true -> pauses polling
        const hiddenSpy = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)
        document.dispatchEvent(new Event('visibilitychange'))
        vi.advanceTimersByTime(2200)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)

        // Restore visibility -> immediate catch-up fetch, then resumes interval polling
        hiddenSpy.mockReturnValue(false)
        document.dispatchEvent(new Event('visibilitychange'))
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)

        vi.advanceTimersByTime(1050)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(3)

        wrapper.unmount()
    })

    it('supports keyboard navigation, MobileCards layout, RTL dir, and Print button', async () => {
        const transport = createMockTransport()
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {})
        const printSpy = vi.fn()
        Object.defineProperty(window, 'print', {
            value: printSpy,
            configurable: true,
        })

        const payload = createTablePayload({
            schema: {
                name: 'mobile_rtl_kb',
                dir: 'rtl',
                capabilities: {
                    keyboard_navigation: true,
                    printable: true,
                    row_selection: true,
                    search: true,
                },
                search: { placeholder: 'Search...', debounce_ms: 150, min_length: 1, max_length: 50 },
                mobile_layout: { mode: 'scroll', breakpoint: 'md' },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name', mobile_primary: true, priority: 1 }),
                createColumnSchema({ key: 'status', label: 'Status', mobile_badge: true, priority: 2 }),
                createColumnSchema({ key: 'amount', label: 'Amount', priority: 3 }),
            ],
            rows: [
                createTableRow({
                    _key: 'm1',
                    _url: '/items/m1',
                    cells: { name: 'Alpha', status: 'Active', amount: '$10' },
                }),
                createTableRow({
                    _key: 'm2',
                    _url: '/items/m2',
                    cells: { name: 'Beta', status: 'Pending', amount: '$20' },
                }),
            ],
        })

        // 1. Desktop grid + RTL + Keyboard Navigation + Print
        const desktopWrap = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        const root = desktopWrap.find('section[data-tabula-table="mobile_rtl_kb"]')
        expect(root.attributes('dir')).toBe('rtl')

        await root.trigger('keydown', { key: 'ArrowDown' })
        expect(desktopWrap.find('[data-tabula-row="m1"]').attributes('data-tabula-focused')).toBe('true')

        await root.trigger('keydown', { key: 'ArrowDown' })
        expect(desktopWrap.find('[data-tabula-row="m2"]').attributes('data-tabula-focused')).toBe('true')

        await root.trigger('keydown', { key: ' ' })
        expect(
            desktopWrap.find<HTMLInputElement>('[data-tabula-row="m2"] input[type="checkbox"]').element.checked,
        ).toBe(true)

        await root.trigger('keydown', { key: 'Enter' })
        expect(assignSpy).toHaveBeenCalledWith('/items/m2')

        await root.trigger('keydown', { key: '/' })
        expect(document.activeElement).toBe(desktopWrap.find('input[type="search"]').element)

        await desktopWrap.find('[data-tabula-print-btn]').trigger('click')
        expect(printSpy).toHaveBeenCalledTimes(1)
        desktopWrap.unmount()

        // 2. Mobile cards mode
        const mobilePayload = createTablePayload({
            ...payload,
            schema: {
                ...payload.schema,
                mobile_layout: { mode: 'cards', breakpoint: 'md' },
            },
        })
        const mobileWrap = mount(DataTable, {
            props: { initial: mobilePayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(mobileWrap.find('[data-tabula-mobile-cards]').exists()).toBe(true)
        expect(mobileWrap.find('[data-tabula-mobile-card="m1"]').text()).toContain('Alpha')
        expect(mobileWrap.find('[data-tabula-mobile-card="m1"]').text()).toContain('Active')
        expect(mobileWrap.find('[data-tabula-mobile-card="m1"]').text()).toContain('$10')
        mobileWrap.unmount()
    })

    it('renders inline TableExpandableRow, :components, #row-detail slot, and action variant classes inside MobileCards', async () => {
        const transport = createMockTransport()
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {})
        const MobileCustomBlock = defineComponent({
            name: 'MobileCustomDetailBlock',
            props: {
                note: { type: String, required: true },
            },
            setup(props) {
                return () => h('div', { 'data-tabula-mobile-custom-detail': props.note }, `Note:${props.note}`)
            },
        })

        const payload = createTablePayload({
            schema: {
                name: 'mobile_expandable',
                mobile_layout: { mode: 'cards', breakpoint: 'md' },
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                },
                row_actions: [
                    {
                        key: 'approve',
                        label: 'Approve',
                        icon: null,
                        type: 'function',
                        variant: 'primary',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: null,
                    },
                    {
                        key: 'archive',
                        label: 'Archive',
                        icon: null,
                        type: 'function',
                        variant: 'danger',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: null,
                    },
                ],
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name', mobile_primary: true })],
            rows: [
                createTableRow({
                    _key: 'mc_1',
                    _url: '/items/mc_1',
                    cells: { name: 'Card One' },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                components: { 'app:mobile-block': MobileCustomBlock },
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Row action buttons inside mobile card apply ACTION_VARIANT_CLASSES
        const approveBtn = wrapper.find('[data-tabula-mobile-card="mc_1"] [data-tabula-action="approve"]')
        const archiveBtn = wrapper.find('[data-tabula-mobile-card="mc_1"] [data-tabula-action="archive"]')
        expect(approveBtn.classes()).toContain('bg-tabula-accent')
        expect(archiveBtn.classes()).toContain('text-tabula-danger')

        // Expanding mobile card renders TableExpandableRow inside <article> with :components
        transport.enqueueRowDetailsResponse({
            row_key: 'mc_1',
            heading: 'Mobile Card Detail',
            sections: [
                {
                    key: 'custom',
                    type: 'component',
                    data: { component: 'app:mobile-block', props: { note: 'hello-mobile' } },
                },
            ],
            actions: [],
        })

        await wrapper.find('[data-tabula-mobile-expand="mc_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const card = wrapper.find('[data-tabula-mobile-card="mc_1"]')
        const expandedPanel = card.find('[data-tabula-expanded-row="mc_1"]')
        expect(expandedPanel.exists()).toBe(true)
        expect(expandedPanel.text()).toContain('Mobile Card Detail')
        expect(expandedPanel.find('[data-tabula-mobile-custom-detail="hello-mobile"]').exists()).toBe(true)

        // Clicking inside expanded detail does not trigger outer card _url navigation
        await expandedPanel.trigger('click')
        expect(assignSpy).not.toHaveBeenCalled()
        wrapper.unmount()

        // Forwarding #row-detail slot into TableMobileCards
        const slottedWrapper = mount(DataTable, {
            props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
            slots: {
                'row-detail': ({ row }) =>
                    h('div', { 'data-tabula-mobile-slot-detail': row._key }, `Custom slot for ${row._key}`),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await slottedWrapper.find('[data-tabula-mobile-expand="mc_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(
            slottedWrapper
                .find('[data-tabula-mobile-card="mc_1"] [data-tabula-mobile-slot-detail="mc_1"]')
                .text(),
        ).toContain('Custom slot for mc_1')
        slottedWrapper.unmount()
    })

    it('guards handleTableKeydown against interactive controls and child elements inside them', async () => {
        const transport = createMockTransport()
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {})

        const payload = createTablePayload({
            schema: {
                name: 'kb_guard_table',
                capabilities: {
                    keyboard_navigation: true,
                    row_selection: true,
                    search: true,
                },
                search: { placeholder: 'Search...', debounce_ms: 150, min_length: 1, max_length: 50 },
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
                ],
                row_actions: [
                    {
                        key: 'view',
                        label: 'View',
                        icon: null,
                        type: 'function',
                        variant: 'default',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: null,
                    },
                ],
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [
                createTableRow({ _key: 'k1', _url: '/items/k1', cells: { name: 'Row 1' } }),
                createTableRow({ _key: 'k2', _url: '/items/k2', cells: { name: 'Row 2' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                'cell-name': ({ row }) =>
                    h('div', { 'data-tabula-stop-row-click': '' }, [
                        h('a', { href: '#link', 'data-test-link': row._key }, String(row.cells['name'])),
                        h('span', { role: 'switch', tabindex: '0', 'data-test-switch': row._key }, 'Toggle'),
                        h('details', [h('summary', { 'data-test-summary': row._key }, 'More')]),
                        h('span', { role: 'checkbox', tabindex: '0', 'data-test-role-checkbox': row._key }, 'Check'),
                        h('span', { role: 'combobox', tabindex: '0', 'data-test-combobox': row._key }, 'Combo'),
                        h('div', { role: 'menu' }, [
                            h('span', { role: 'menuitem', tabindex: '0', 'data-test-menuitem': row._key }, 'Item'),
                        ]),
                        h('div', { role: 'listbox' }, [
                            h('span', { role: 'option', tabindex: '0', 'data-test-option': row._key }, 'Opt'),
                        ]),
                        h('span', { role: 'button', tabindex: '0', 'data-test-role-btn': row._key }, [
                            h('span', { 'data-test-role-btn-child': row._key }, 'Inner'),
                        ]),
                    ]),
            },
            attachTo: document.body,
        })

        const root = wrapper.find('section[data-tabula-table="kb_guard_table"]')
        // Focus row 1 via root keydown
        await root.trigger('keydown', { key: 'ArrowDown' })
        expect(wrapper.find('[data-tabula-row="k1"]').attributes('data-tabula-focused')).toBe('true')

        const interactiveSelectors = [
            '[data-tabula-row="k1"] [data-tabula-action="view"]',
            '[data-tabula-row="k1"] [data-test-link="k1"]',
            '[data-tabula-row="k1"] [data-test-switch="k1"]',
            '[data-tabula-row="k1"] [data-test-summary="k1"]',
            '[data-tabula-row="k1"] [data-test-role-checkbox="k1"]',
            '[data-tabula-row="k1"] [data-test-combobox="k1"]',
            '[data-tabula-row="k1"] [data-test-menuitem="k1"]',
            '[data-tabula-row="k1"] [data-test-option="k1"]',
            '[data-tabula-row="k1"] [data-test-role-btn-child="k1"]',
            '[role="tab"][data-tabula-tab="open"]',
        ]

        for (const selector of interactiveSelectors) {
            const target = wrapper.find(selector)
            expect(target.exists()).toBe(true)
            await target.trigger('keydown', { key: ' ' })
            await target.trigger('keydown', { key: 'Enter' })
            await target.trigger('keydown', { key: 'ArrowDown' })
            await target.trigger('keydown', { key: '/' })
        }

        // Focus stayed on k1, no row selected, no _url navigation, search input not focused
        expect(wrapper.find('[data-tabula-row="k1"]').attributes('data-tabula-focused')).toBe('true')
        expect(
            wrapper.find<HTMLInputElement>('[data-tabula-row="k1"] input[type="checkbox"]').element.checked,
        ).toBe(false)
        expect(assignSpy).not.toHaveBeenCalled()
        expect(document.activeElement).not.toBe(wrapper.find('input[type="search"]').element)

        // Direct keydown on root still works
        await root.trigger('keydown', { key: ' ' })
        expect(
            wrapper.find<HTMLInputElement>('[data-tabula-row="k1"] input[type="checkbox"]').element.checked,
        ).toBe(true)

        wrapper.unmount()
    })

    it('resets TableExpandableRow activeSectionTab when row._key changes and resolves sub_table_key without duplicating sub_tables', async () => {
        const transport = createMockTransport()
        const subPayload = createTablePayload({
            schema: { name: 'nested_items' },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 'sub_1', cells: { sku: 'SUB-101' } })],
        })

        const payload = createTablePayload({
            schema: {
                name: 'drawer_tabs_subtable',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'slide_over',
                },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [
                createTableRow({ _key: 'row_a', cells: { name: 'Row A' } }),
                createTableRow({ _key: 'row_b', cells: { name: 'Row B' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        transport.enqueueRowDetailsResponse({
            row_key: 'row_a',
            heading: 'Row A Detail',
            sections: [
                { key: 'ov', tab: 'Overview', type: 'key_value', data: { Info: 'A-Overview' } },
                { key: 'lg', tab: 'Logs', type: 'key_value', data: { Info: 'A-Logs' } },
            ],
            actions: [],
        })
        await wrapper.find('[data-tabula-expand-btn="row_a"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-slide-over-drawer]')
        // Switch to 'Logs' tab on row_a
        const logsTab = drawer.findAll('[role="tab"]').find((el) => el.text() === 'Logs')
        expect(logsTab).toBeDefined()
        await logsTab!.trigger('click')
        await nextTick()
        expect(drawer.text()).toContain('A-Logs')

        // Navigate Next to row_b which has same tabs + a sub_table_key section
        transport.enqueueRowDetailsResponse({
            row_key: 'row_b',
            heading: 'Row B Detail',
            sections: [
                { key: 'ov', tab: 'Overview', type: 'key_value', data: { Info: 'B-Overview' } },
                {
                    key: 'items_section',
                    tab: 'Overview',
                    type: 'sub_table',
                    data: { sub_table_key: 'custom_items' },
                },
                { key: 'lg', tab: 'Logs', type: 'key_value', data: { Info: 'B-Logs' } },
            ],
            actions: [],
            sub_tables: {
                custom_items: subPayload,
            },
        })
        await drawer.find('[data-tabula-drawer-next]').trigger('click')
        await flushPromises()

        // activeSectionTab reset -> Overview tab is selected, not Logs
        const selectedTabs = drawer.findAll('[role="tab"][aria-selected="true"]')
        expect(selectedTabs).toHaveLength(1)
        expect(selectedTabs[0]?.text()).toBe('Overview')
        expect(drawer.text()).toContain('B-Overview')
        expect(drawer.text()).not.toContain('B-Logs')

        // sub_table_key resolved to custom_items once (not duplicated in unreferencedSubTables)
        const subTables = drawer.findAll('[data-tabula-sub-table]')
        expect(subTables).toHaveLength(1)
        expect(subTables[0]?.attributes('data-tabula-sub-table')).toBe('items_section')
        expect(subTables[0]?.text()).toContain('SUB-101')

        wrapper.unmount()
    })
})

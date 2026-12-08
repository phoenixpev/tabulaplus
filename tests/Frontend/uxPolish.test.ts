import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, h, nextTick, ref } from 'vue'
import TruncatedTextCell from '../../resources/js/cells/TruncatedTextCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { urlStateCoordinator } from '../../resources/js/composables/useUrlStateCoordinator'
import { resolveIcon } from '../../resources/js/icons'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import type { ActionSchema, ColumnSchema, GroupActionSchema } from '../../resources/js/types/schema'
import type { TableRow } from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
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

function createMockDataTransfer(): {
    effectAllowed: string
    dropEffect: string
    setData: (format: string, data: string) => void
    getData: (format: string) => string
} {
    const store = new Map<string, string>()
    return {
        effectAllowed: 'uninitialized',
        dropEffect: 'none',
        setData(format: string, data: string) {
            store.set(format, data)
        },
        getData(format: string) {
            return store.get(format) ?? ''
        },
    }
}

function mountTruncatedCell(opts: {
    value: unknown
    componentProps?: Record<string, unknown>
    label?: string
}) {
    const column: ColumnSchema = createColumnSchema({
        key: 'notes',
        label: opts.label ?? 'Customer Notes',
    })
    const row = createTableRow({
        _key: 'row_1',
        cells: { notes: opts.value },
    })
    const Host = defineComponent({
        setup() {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => 'en-US'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
            })

            return () =>
                h(TruncatedTextCell, {
                    value: opts.value,
                    row,
                    column,
                    componentProps: opts.componentProps ?? {},
                    allowedInteractions: [],
                    isBusy: false,
                    error: null,
                    invoke: async () => ({
                        ok: true,
                        status: 'success' as const,
                        value: opts.value,
                        refresh: 'none' as const,
                        meta: {},
                    }),
                    validate: async () => true,
                })
        },
    })

    return mount(Host, { attachTo: document.body })
}

function createOrderRows(page: number, perPage: number): TableRow[] {
    const start = (page - 1) * perPage + 1
    return Array.from({ length: perPage }, (_, idx) => {
        const num = start + idx
        return createTableRow({
            _key: `row-${num}`,
            cells: {
                name: `Order ${num}`,
                status: page === 1 ? 'pending' : 'shipped',
            },
        })
    })
}

describe('Tabula UX Polish & Enhancements', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        localStorage.clear()
        sessionStorage.clear()
        document.body.innerHTML = ''
        mockRouter.get.mockReset()
        mockRouter.reload.mockReset()
        mockRouter.prefetch.mockReset()
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    describe('1. Ultra-minimal theme preset', () => {
        it('renders zero-chrome root, hairline borders, and ultra-tight padding across toolbar, headers, cells, bulk bar, and pagination', async () => {
            const payload = createTablePayload({
                schema: {
                    name: 'minimal_orders',
                    theme: 'minimal',
                    capabilities: {
                        search: true,
                        row_selection: true,
                    },
                    per_page_options: [10, 25, 50],
                    bulk_actions: [makeLeafAction('archive', 'Archive')],
                    row_actions: [makeLeafAction('open', 'Open')],
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Order', sortable: true }),
                    createColumnSchema({ key: 'total', label: 'Total' }),
                ],
                rows: [
                    createTableRow({ _key: 'm1', cells: { name: 'ORD-1', total: '$10' } }),
                    createTableRow({ _key: 'm2', cells: { name: 'ORD-2', total: '$20' } }),
                ],
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 2,
                    total: 20,
                    last_page: 2,
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
            })

            const section = wrapper.find('section[data-tabula-table="minimal_orders"]')
            expect(section.attributes('data-tabula-theme')).toBe('minimal')
            const rootClasses = section.classes()
            expect(rootClasses).toContain('p-0')
            expect(rootClasses).toContain('border-0')
            expect(rootClasses).toContain('shadow-none')
            expect(rootClasses).toContain('bg-transparent')
            expect(rootClasses).not.toContain('rounded-tabula')
            expect(rootClasses).not.toContain('shadow-xs')

            const toolbar = wrapper.find('[data-tabula-toolbar]')
            expect(toolbar.classes()).toContain('px-1')
            expect(toolbar.classes()).toContain('py-1')
            expect(toolbar.classes()).toContain('gap-1')
            expect(toolbar.classes()).toContain('bg-transparent')
            expect(toolbar.classes()).not.toContain('px-4')

            const tableEl = wrapper.find('table')
            expect(tableEl.classes()).toContain('border-separate')
            expect(tableEl.classes()).toContain('border-spacing-0')
            expect(tableEl.classes()).not.toContain('border-collapse')

            const thead = wrapper.find('thead')
            expect(thead.classes()).toContain('bg-transparent')
            expect(thead.classes()).toContain('text-[11px]')
            expect(thead.classes()).not.toContain('border-b')
            expect(thead.classes()).not.toContain('bg-tabula-surface-subtle')

            const ths = wrapper.findAll('thead th')
            expect(ths.length).toBeGreaterThan(0)
            for (const th of ths) {
                expect(th.classes()).toContain('border-b')
                expect(th.classes()).toContain('border-tabula-border/50')
                expect(th.classes()).toContain('px-1.5')
                expect(th.classes()).toContain('py-1')
                expect(th.classes()).toContain('text-[11px]')
                expect(th.classes()).not.toContain('px-4')
                expect(th.classes()).not.toContain('py-3')
            }

            const tbody = wrapper.find('tbody')
            expect(tbody.classes()).toContain(
                '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-b',
            )
            expect(tbody.classes()).toContain(
                '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-tabula-border/50',
            )
            expect(tbody.classes()).not.toContain('divide-y')
            expect(tbody.classes()).not.toContain('divide-tabula-border/50')
            expect(tbody.classes()).toContain('bg-transparent')
            expect(tbody.classes()).not.toContain('bg-tabula-surface')

            const tds = wrapper.findAll('tbody td[data-tabula-cell]')
            expect(tds.length).toBe(4)
            for (const td of tds) {
                expect(td.classes()).toContain('px-1.5')
                expect(td.classes()).toContain('py-0.5')
                expect(td.classes()).toContain('text-xs')
                expect(td.classes()).toContain('leading-tight')
                expect(td.classes()).not.toContain('px-4')
                expect(td.classes()).not.toContain('py-3')
            }

            const pagination = wrapper.find('[data-tabula-pagination]')
            expect(pagination.classes()).toContain('px-1')
            expect(pagination.classes()).toContain('py-1')
            expect(pagination.classes()).toContain('text-xs')
            expect(pagination.classes()).toContain('bg-transparent')
            expect(pagination.classes()).not.toContain('bg-tabula-surface-subtle/40')

            // Check BulkBar also adopts ultra-tight padding when a row is selected
            await wrapper.find('[data-tabula-row="m1"] input[type="checkbox"]').setValue(true)
            const bulkBar = wrapper.find('[data-tabula-bulk-bar]')
            expect(bulkBar.exists()).toBe(true)
            expect(bulkBar.classes()).toContain('px-1')
            expect(bulkBar.classes()).toContain('py-1')
        })
    })

    describe('2 & 5. Obvious column resize handles & direct drag-and-drop column reordering', () => {
        it('renders discoverable hairline resize handles, supports double-click auto-fit & RTL-aware keyboard resize', async () => {
            const payload = createTablePayload({
                schema: {
                    name: 'resizable_cols',
                    capabilities: { column_resizing: true, column_ordering: true },
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Name', resizable: true }),
                    createColumnSchema({ key: 'notes', label: 'Notes', resizable: false }),
                ],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { name: 'Extremely Long Product Name Here', notes: 'Short' },
                    }),
                ],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
            })

            const nameHandle = wrapper.find('[data-tabula-resize-handle="name"]')
            expect(nameHandle.exists()).toBe(true)
            expect(nameHandle.attributes('role')).toBe('separator')
            expect(nameHandle.attributes('aria-orientation')).toBe('vertical')
            expect(nameHandle.attributes('tabindex')).toBe('0')
            expect(nameHandle.attributes('draggable')).toBe('false')
            expect(nameHandle.attributes('title')).toBe(
                'Drag to resize column (double-click to auto-fit)',
            )
            expect(nameHandle.classes()).toContain('cursor-col-resize')
            expect(nameHandle.classes()).toContain('w-3.5')
            expect(nameHandle.classes()).not.toContain('w-2')
            expect(nameHandle.find('[data-tabula-resize-grip]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-resize-handle="notes"]').exists()).toBe(false)

            // Double-click auto-fits column width
            await nameHandle.trigger('dblclick')
            const nameTh = wrapper.find('th[data-tabula-draggable-column="name"]')
            const notesTh = wrapper.find('th[data-tabula-draggable-column="notes"]')
            expect(nameTh.classes()).toContain('pe-5')
            expect(notesTh.classes()).not.toContain('pe-5')
            expect(notesTh.classes()).not.toContain('pe-4')
            const autoWidth = Number.parseInt(
                (nameTh.element as HTMLElement).style.width.replace('px', ''),
                10,
            )
            expect(autoWidth).toBeGreaterThan(150)

            // Keyboard ArrowRight grows width in LTR (+16), ArrowLeft shrinks (-16)
            await nameHandle.trigger('keydown', { key: 'ArrowRight' })
            const grownWidth = Number.parseInt(
                (nameTh.element as HTMLElement).style.width.replace('px', ''),
                10,
            )
            expect(grownWidth).toBe(autoWidth + 16)

            await nameHandle.trigger('keydown', { key: 'ArrowLeft' })
            const shrunkWidth = Number.parseInt(
                (nameTh.element as HTMLElement).style.width.replace('px', ''),
                10,
            )
            expect(shrunkWidth).toBe(autoWidth)

            // RTL reverses ArrowLeft/ArrowRight growth direction cleanly
            const rtlPayload = createTablePayload({
                schema: {
                    name: 'rtl_resizable',
                    dir: 'rtl',
                    capabilities: { column_resizing: true },
                },
                columns: [createColumnSchema({ key: 'name', label: 'الاسم', width: '160px' })],
                rows: [createTableRow({ _key: 'r1', cells: { name: 'Alpha' } })],
            })
            const rtlWrapper = mount(DataTable, {
                props: { initial: rtlPayload, transport: createMockTransport(), options: { syncUrl: false } },
            })
            const rtlHandle = rtlWrapper.find('[data-tabula-resize-handle="name"]')
            await rtlHandle.trigger('keydown', { key: 'ArrowLeft' })
            const rtlTh = rtlWrapper.findAll('thead th')[0]!
            const rtlWidth = Number.parseInt(
                (rtlTh.element as HTMLElement).style.width.replace('px', ''),
                10,
            )
            expect(rtlWidth).toBeGreaterThan(150)
        })

        it('reorders columns via dedicated drag handle, persists via PreferenceStore, blocks locked/pinned-incompatible drops, and ignores th or resize handle drags', async () => {
            const payload = createTablePayload({
                schema: {
                    name: 'dnd_cols_table',
                    preference_driver: 'client',
                    capabilities: {
                        column_ordering: true,
                        column_resizing: true,
                        column_pinning: true,
                    },
                },
                columns: [
                    createColumnSchema({ key: 'id', label: 'ID', default_pin: 'left' }),
                    createColumnSchema({ key: 'name', label: 'Name' }),
                    createColumnSchema({ key: 'email', label: 'Email' }),
                    createColumnSchema({ key: 'locked_col', label: 'Locked', meta: { locked: true } }),
                ],
                dynamic: {
                    client_storage_scope: 'scope_dnd',
                },
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { id: 1, name: 'Alice', email: 'a@example.com', locked_col: 'Sys' },
                    }),
                ],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
            })

            const nameTh = wrapper.find('th[data-tabula-draggable-column="name"]')
            const emailTh = wrapper.find('th[data-tabula-draggable-column="email"]')
            const idTh = wrapper.find('th[data-tabula-draggable-column="id"]')
            // <th> elements act as drop targets and must NEVER be directly draggable
            expect(nameTh.attributes('draggable')).toBeUndefined()
            expect(emailTh.attributes('draggable')).toBeUndefined()
            expect(idTh.attributes('draggable')).toBeUndefined()
            expect(nameTh.classes()).not.toContain('cursor-grab')
            expect(emailTh.classes()).not.toContain('cursor-grab')

            const nameDragHandle = nameTh.find('[data-tabula-column-drag-handle="name"]')
            const emailDragHandle = emailTh.find('[data-tabula-column-drag-handle="email"]')
            const idDragHandle = idTh.find('[data-tabula-column-drag-handle="id"]')
            expect(nameDragHandle.element.tagName).toBe('SPAN')
            expect(nameDragHandle.attributes('draggable')).toBe('true')
            expect(nameDragHandle.attributes('aria-label')).toBe('Drag to reorder Name column')
            expect(nameDragHandle.attributes('title')).toBe('Drag to reorder Name column')
            expect(nameDragHandle.classes()).toContain('cursor-grab')
            expect(emailDragHandle.attributes('draggable')).toBe('true')
            expect(idDragHandle.attributes('draggable')).toBe('true')

            // Locked column must not be draggable or render a drag handle
            const allThTexts = wrapper.findAll('thead th')
            const lockedTh = allThTexts.find((el) => el.text().includes('Locked'))!
            expect(lockedTh.attributes('data-tabula-draggable-column')).toBeUndefined()
            expect(lockedTh.attributes('draggable')).toBeUndefined()
            expect(lockedTh.find('[data-tabula-column-drag-handle]').exists()).toBe(false)

            // Starting drag directly on <th> or on resize handle must NOT start column reorder
            const thDirectDt = createMockDataTransfer()
            await nameTh.trigger('dragstart', { dataTransfer: thDirectDt })
            expect(thDirectDt.getData('text/x-tabula-column')).toBe('')

            const resizeHandle = nameTh.find('[data-tabula-resize-handle="name"]')
            const resizeDt = createMockDataTransfer()
            await resizeHandle.trigger('dragstart', { dataTransfer: resizeDt })
            expect(resizeDt.getData('text/x-tabula-column')).toBe('')

            // Dragging 'email' over pinned 'id' must not show drop edge or reorder
            const dtCrossZone = createMockDataTransfer()
            await emailDragHandle.trigger('dragstart', { dataTransfer: dtCrossZone })
            await idTh.trigger('dragover', { dataTransfer: dtCrossZone })
            expect(idTh.attributes('data-tabula-column-drop-edge')).toBeUndefined()
            await idTh.trigger('drop', { dataTransfer: dtCrossZone })
            await emailDragHandle.trigger('dragend')

            // Valid drag from dedicated handle: 'email' -> 'name' sets ghost to parent <th>, shows drop edge, and updates order + PreferenceStore
            vi.useFakeTimers()
            const setDragImage = vi.fn()
            const dtValid = { ...createMockDataTransfer(), setDragImage }
            await emailDragHandle.trigger('dragstart', { dataTransfer: dtValid })
            expect(setDragImage).toHaveBeenCalledWith(emailTh.element, 12, 12)
            await nameTh.trigger('dragover', { dataTransfer: dtValid, clientX: 5 })
            expect(['start', 'end']).toContain(nameTh.attributes('data-tabula-column-drop-edge'))
            await nameTh.trigger('drop', { dataTransfer: dtValid })
            await nextTick()

            expect(nameTh.attributes('data-tabula-column-drop-edge')).toBeUndefined()
            const orderedHeaders = wrapper
                .findAll('th[data-tabula-draggable-column]')
                .map((el) => el.attributes('data-tabula-draggable-column'))
            expect(orderedHeaders).toEqual(['id', 'email', 'name'])

            // Verify client preference storage persisted the new order after 200ms debounce
            vi.advanceTimersByTime(250)
            vi.useRealTimers()
            const storedRaw = localStorage.getItem('tabula:scope_dnd:dnd_cols_table:v1')
            expect(storedRaw).toBeTruthy()
            expect(JSON.parse(storedRaw!).columns.order).toEqual(['id', 'email', 'name', 'locked_col'])
        })

        it('separates resize handles from drag handles and applies density-aware logical end buffer padding on resizable headers', async () => {
            const mountForConfig = (config: { theme?: 'default' | 'minimal'; density?: 'compact' | 'comfortable' | 'spacious' }) =>
                mount(DataTable, {
                    props: {
                        initial: createTablePayload({
                            schema: {
                                name: `padding_${config.theme ?? 'default'}_${config.density ?? 'comfortable'}`,
                                ...(config.theme ? { theme: config.theme } : {}),
                                ...(config.density ? { default_density: config.density } : {}),
                                capabilities: {
                                    column_resizing: true,
                                    column_ordering: true,
                                },
                            },
                            columns: [
                                createColumnSchema({ key: 'name', label: 'Name', sortable: true, resizable: true }),
                                createColumnSchema({ key: 'notes', label: 'Notes', resizable: false }),
                                createColumnSchema({ key: 'locked_col', label: 'Locked', sortable: true, resizable: true, meta: { locked: true } }),
                            ],
                            rows: [createTableRow({ _key: 'r1', cells: { name: 'Alpha', notes: 'Memo', locked_col: 'L1' } })],
                        }),
                        transport: createMockTransport(),
                        options: { syncUrl: false },
                    },
                })

            const expectedPadding: Array<{
                config: { theme?: 'default' | 'minimal'; density?: 'compact' | 'comfortable' | 'spacious' }
                endClass: string
                pxClass: string
            }> = [
                { config: { theme: 'minimal' }, endClass: 'pe-4', pxClass: 'px-1.5' },
                { config: { density: 'compact' }, endClass: 'pe-4', pxClass: 'px-3' },
                { config: { density: 'comfortable' }, endClass: 'pe-5', pxClass: 'px-4' },
                { config: { density: 'spacious' }, endClass: 'pe-5', pxClass: 'px-5' },
            ]

            for (const entry of expectedPadding) {
                const wrapper = mountForConfig(entry.config)
                const nameTh = wrapper.find('th[data-tabula-draggable-column="name"]')
                const notesTh = wrapper.find('th[data-tabula-draggable-column="notes"]')
                const lockedTh = wrapper.findAll('thead th').find((el) => el.text().includes('Locked'))!

                expect(nameTh.attributes('draggable')).toBeUndefined()
                expect(nameTh.classes()).toContain(entry.pxClass)
                expect(nameTh.classes()).toContain(entry.endClass)
                expect(notesTh.classes()).not.toContain('pe-4')
                expect(notesTh.classes()).not.toContain('pe-5')
                expect(lockedTh.classes()).toContain(entry.endClass)

                const dragHandle = nameTh.find('[data-tabula-column-drag-handle="name"]')
                expect(dragHandle.exists()).toBe(true)
                expect(dragHandle.element.tagName).toBe('SPAN')
                expect(dragHandle.attributes('draggable')).toBe('true')
                expect(dragHandle.findAll('circle')).toHaveLength(6)

                // Sort button omits -ms-1 when drag handle is present, keeps -ms-1 when locked
                const nameSortBtn = nameTh.find('button')
                const lockedSortBtn = lockedTh.find('button')
                expect(nameSortBtn.classes()).not.toContain('-ms-1')
                expect(lockedSortBtn.classes()).toContain('-ms-1')

                const resizeHandle = nameTh.find('[data-tabula-resize-handle="name"]')
                expect(resizeHandle.attributes('draggable')).toBe('false')
                expect(resizeHandle.classes()).toContain('w-3.5')
                expect(resizeHandle.classes()).toContain('inset-y-0')
                expect(resizeHandle.classes()).toContain('end-0')
                expect(resizeHandle.find('[data-tabula-resize-grip]').exists()).toBe(true)

                wrapper.unmount()
            }
        })

        it('never initiates column reordering or writes preferences when interacting with resize handles', async () => {
            const clientWrapper = mount(DataTable, {
                props: {
                    initial: createTablePayload({
                        schema: {
                            name: 'resize_no_reorder_client',
                            preference_driver: 'client',
                            capabilities: {
                                column_ordering: true,
                                column_resizing: true,
                            },
                        },
                        dynamic: {
                            client_storage_scope: 'scope_resize_guard',
                        },
                        columns: [
                            createColumnSchema({ key: 'name', label: 'Name', resizable: true }),
                            createColumnSchema({ key: 'email', label: 'Email', resizable: true }),
                        ],
                        rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', email: 'a@example.com' } })],
                    }),
                    transport: createMockTransport(),
                    options: { syncUrl: false },
                },
                attachTo: document.body,
            })

            const clientNameHandle = clientWrapper.find('[data-tabula-resize-handle="name"]')
            const clientEmailTh = clientWrapper.find('th[data-tabula-draggable-column="email"]')
            const clientDt = createMockDataTransfer()

            await clientNameHandle.trigger('mousedown', { clientX: 140 })
            await clientNameHandle.trigger('dragstart', { dataTransfer: clientDt })
            expect(clientDt.getData('text/x-tabula-column')).toBe('')
            await clientEmailTh.trigger('dragover', { dataTransfer: clientDt })
            expect(clientEmailTh.attributes('data-tabula-column-drop-edge')).toBeUndefined()
            await clientEmailTh.trigger('drop', { dataTransfer: clientDt })

            expect(
                clientWrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['name', 'email'])
            expect(localStorage.getItem('tabula:scope_resize_guard:resize_no_reorder_client:v1')).toBeNull()
            document.dispatchEvent(new MouseEvent('mouseup', { clientX: 140 }))
            clientWrapper.unmount()

            const transport = createMockTransport()
            const serverPayload = createTablePayload({
                schema: {
                    name: 'resize_no_reorder_server',
                    preference_driver: 'session',
                    capabilities: {
                        column_ordering: true,
                        column_resizing: true,
                    },
                },
                endpoints: { set: '/tables/resize_no_reorder_server/set' },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Name', resizable: true }),
                    createColumnSchema({ key: 'email', label: 'Email', resizable: true }),
                ],
                rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', email: 'a@example.com' } })],
            })

            const serverWrapper = mount(DataTable, {
                props: { initial: serverPayload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            })

            const nameTh = serverWrapper.find('th[data-tabula-draggable-column="name"]')
            const emailTh = serverWrapper.find('th[data-tabula-draggable-column="email"]')
            const resizeHandle = nameTh.find('[data-tabula-resize-handle="name"]')
            const dt = createMockDataTransfer()

            await resizeHandle.trigger('mousedown', { clientX: 140 })
            await resizeHandle.trigger('dragstart', { dataTransfer: dt })
            expect(dt.getData('text/x-tabula-column')).toBe('')

            await emailTh.trigger('dragover', { dataTransfer: dt })
            expect(emailTh.attributes('data-tabula-column-drop-edge')).toBeUndefined()
            await emailTh.trigger('drop', { dataTransfer: dt })
            document.dispatchEvent(new MouseEvent('mouseup', { clientX: 160 }))
            await nextTick()

            const orderedHeaders = serverWrapper
                .findAll('th[data-tabula-draggable-column]')
                .map((el) => el.attributes('data-tabula-draggable-column'))
            expect(orderedHeaders).toEqual(['name', 'email'])
            expect(transport.setCalls).toHaveLength(0)

            // Confirm dragging from the dedicated handle still emits save_preferences
            const emailHandle = serverWrapper.find('[data-tabula-column-drag-handle="email"]')
            const validDt = createMockDataTransfer()
            await emailHandle.trigger('dragstart', { dataTransfer: validDt })
            await nameTh.trigger('drop', { dataTransfer: validDt })
            await flushPromises()
            expect(
                serverWrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['email', 'name'])
            expect(transport.setCalls).toHaveLength(1)
            expect(transport.setCalls[0]?.payload).toMatchObject({
                operation: 'save_preferences',
                columns: { order: ['email', 'name'] },
            })

            serverWrapper.unmount()
        })

        it('supports LTR and RTL start/end drop-edge indicators when dragging from the dedicated column drag handle', async () => {
            const buildTable = (dir: 'ltr' | 'rtl') =>
                mount(DataTable, {
                    props: {
                        initial: createTablePayload({
                            schema: {
                                name: `dnd_dir_${dir}`,
                                dir,
                                capabilities: {
                                    column_ordering: true,
                                    column_resizing: true,
                                },
                            },
                            columns: [
                                createColumnSchema({ key: 'name', label: 'Name' }),
                                createColumnSchema({ key: 'email', label: 'Email' }),
                            ],
                            rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', email: 'a@example.com' } })],
                        }),
                        transport: createMockTransport(),
                        options: { syncUrl: false },
                    },
                })

            // LTR: left half -> 'start', right half -> 'end', and setDragImage receives <th> + pointer offsets
            const ltrWrapper = buildTable('ltr')
            const ltrNameTh = ltrWrapper.find('th[data-tabula-draggable-column="name"]')
            const ltrEmailTh = ltrWrapper.find('th[data-tabula-draggable-column="email"]')
            const ltrEmailHandle = ltrWrapper.find('[data-tabula-column-drag-handle="email"]')

            vi.spyOn(ltrEmailTh.element, 'getBoundingClientRect').mockReturnValue({
                left: 200,
                right: 360,
                top: 20,
                bottom: 60,
                width: 160,
                height: 40,
                x: 200,
                y: 20,
                toJSON: () => ({}),
            })
            vi.spyOn(ltrNameTh.element, 'getBoundingClientRect').mockReturnValue({
                left: 40,
                right: 200,
                top: 20,
                bottom: 60,
                width: 160,
                height: 40,
                x: 40,
                y: 20,
                toJSON: () => ({}),
            })

            const setDragImage = vi.fn()
            const ltrDt = { ...createMockDataTransfer(), setDragImage }
            await ltrEmailHandle.trigger('dragstart', { dataTransfer: ltrDt, clientX: 215, clientY: 36 })
            expect(setDragImage).toHaveBeenCalledWith(ltrEmailTh.element, 15, 16)

            await ltrNameTh.trigger('dragover', { dataTransfer: ltrDt, clientX: 60 })
            expect(ltrNameTh.attributes('data-tabula-column-drop-edge')).toBe('start')
            expect(ltrNameTh.classes()).toContain('border-s-2')

            await ltrNameTh.trigger('dragover', { dataTransfer: ltrDt, clientX: 180 })
            expect(ltrNameTh.attributes('data-tabula-column-drop-edge')).toBe('end')
            expect(ltrNameTh.classes()).toContain('border-e-2')

            await ltrNameTh.trigger('drop', { dataTransfer: ltrDt })
            await nextTick()
            expect(
                ltrWrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['email', 'name'])
            ltrWrapper.unmount()

            // RTL: left half -> 'end', right half -> 'start'
            const rtlWrapper = buildTable('rtl')
            const rtlNameTh = rtlWrapper.find('th[data-tabula-draggable-column="name"]')
            const rtlEmailHandle = rtlWrapper.find('[data-tabula-column-drag-handle="email"]')

            vi.spyOn(rtlNameTh.element, 'getBoundingClientRect').mockReturnValue({
                left: 40,
                right: 200,
                top: 20,
                bottom: 60,
                width: 160,
                height: 40,
                x: 40,
                y: 20,
                toJSON: () => ({}),
            })

            const rtlDt = createMockDataTransfer()
            await rtlEmailHandle.trigger('dragstart', { dataTransfer: rtlDt })

            await rtlNameTh.trigger('dragover', { dataTransfer: rtlDt, clientX: 60 })
            expect(rtlNameTh.attributes('data-tabula-column-drop-edge')).toBe('end')
            expect(rtlNameTh.classes()).toContain('border-e-2')

            await rtlNameTh.trigger('dragover', { dataTransfer: rtlDt, clientX: 180 })
            expect(rtlNameTh.attributes('data-tabula-column-drop-edge')).toBe('start')
            expect(rtlNameTh.classes()).toContain('border-s-2')

            await rtlNameTh.trigger('drop', { dataTransfer: rtlDt })
            await nextTick()
            expect(
                rtlWrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['email', 'name'])
            rtlWrapper.unmount()
        })

        it('disables column drag handles (draggable="false") and blocks dragstart while a column resize is active', async () => {
            const payload = createTablePayload({
                schema: {
                    name: 'active_resize_guard',
                    capabilities: {
                        column_ordering: true,
                        column_resizing: true,
                    },
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Name', resizable: true }),
                    createColumnSchema({ key: 'email', label: 'Email', resizable: true }),
                ],
                rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', email: 'a@example.com' } })],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
                attachTo: document.body,
            })

            const nameTh = wrapper.find('th[data-tabula-draggable-column="name"]')
            const nameResizeHandle = nameTh.find('[data-tabula-resize-handle="name"]')
            const nameResizeGrip = nameResizeHandle.find('[data-tabula-resize-grip]')
            const nameDragHandle = wrapper.find('[data-tabula-column-drag-handle="name"]')
            const emailDragHandle = wrapper.find('[data-tabula-column-drag-handle="email"]')

            expect(nameDragHandle.attributes('draggable')).toBe('true')
            expect(emailDragHandle.attributes('draggable')).toBe('true')

            // Activate resize via mousedown on resize handle
            await nameResizeHandle.trigger('mousedown', { clientX: 120 })
            await nextTick()

            expect(nameResizeHandle.attributes('data-tabula-resizing')).toBe('true')
            expect(nameResizeHandle.classes()).toContain('bg-tabula-accent/25')
            expect(nameResizeGrip.classes()).toContain('w-[3px]')
            expect(nameDragHandle.attributes('draggable')).toBe('false')
            expect(emailDragHandle.attributes('draggable')).toBe('false')
            expect(nameDragHandle.classes()).toContain('pointer-events-none')
            expect(emailDragHandle.classes()).toContain('pointer-events-none')

            // Even if dragstart is dispatched synthetically during active resize, it is prevented and ignored
            const blockedDt = createMockDataTransfer()
            await emailDragHandle.trigger('dragstart', { dataTransfer: blockedDt })
            expect(blockedDt.getData('text/x-tabula-column')).toBe('')
            await nameTh.trigger('drop', { dataTransfer: blockedDt })
            expect(
                wrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['name', 'email'])

            // Release mouse via document mouseup -> restores draggable="true" and allows drag-reordering
            document.dispatchEvent(new MouseEvent('mouseup', { clientX: 160 }))
            await nextTick()

            expect(nameResizeHandle.attributes('data-tabula-resizing')).toBeUndefined()
            expect(nameDragHandle.attributes('draggable')).toBe('true')
            expect(emailDragHandle.attributes('draggable')).toBe('true')

            // Also verify synthetic touchstart (no Touch objects in happy-dom) safely disables drag handles until touchend
            await nameResizeHandle.trigger('touchstart')
            await nextTick()
            expect(nameResizeHandle.attributes('data-tabula-resizing')).toBe('true')
            expect(emailDragHandle.attributes('draggable')).toBe('false')
            document.dispatchEvent(new Event('touchend'))
            await nextTick()
            expect(nameResizeHandle.attributes('data-tabula-resizing')).toBeUndefined()
            expect(emailDragHandle.attributes('draggable')).toBe('true')

            // Now drag-reordering works cleanly
            const validDt = createMockDataTransfer()
            await emailDragHandle.trigger('dragstart', { dataTransfer: validDt })
            expect(validDt.getData('text/x-tabula-column')).toBe('email')
            await nameTh.trigger('drop', { dataTransfer: validDt })
            await nextTick()
            expect(
                wrapper
                    .findAll('th[data-tabula-draggable-column]')
                    .map((el) => el.attributes('data-tabula-draggable-column')),
            ).toEqual(['email', 'name'])

            wrapper.unmount()
        })
    })

    describe('3. Ellipsis (...) dropdown action menu & keyboard accessibility', () => {
        it('registers moreHorizontal icon and renders ellipsis menus for ActionGroup, icon_only, and schema.row_actions_menu', async () => {
            const moreHoriz = resolveIcon('moreHorizontal')
            const iconWrapper = mount(defineComponent({ render: () => h(moreHoriz) }))
            expect(moreHoriz.name).toBe('TabulaIconMoreHorizontal')
            expect(iconWrapper.findAll('circle').map((c) => c.attributes('cx'))).toEqual([
                '5',
                '10',
                '15',
            ])

            const transport = createMockTransport()
            transport.enqueueActionResponse({
                ok: true,
                status: 'success',
                message: 'Done',
                refresh: 'none',
                clear_selection: false,
                redirect: null,
                download: null,
                undo: null,
                row: null,
                meta: {},
            })

            const payload = createTablePayload({
                schema: {
                    name: 'ellipsis_menus',
                    capabilities: { row_selection: true },
                    header_actions: [
                        makeGroupAction(
                            'tb_more',
                            'More toolbar actions',
                            [makeLeafAction('tb_sync', 'Sync now'), makeLeafAction('tb_clean', 'Clean cache')],
                            { trigger_style: 'ellipsis' },
                        ),
                        makeLeafAction('tb_icon', 'Quick Add', { icon: 'plus', icon_only: true }),
                    ],
                    bulk_actions: [
                        makeGroupAction(
                            'bulk_more',
                            'More bulk actions',
                            [makeLeafAction('bulk_tag', 'Add Tag'), makeLeafAction('bulk_del', 'Delete Selected', { variant: 'danger' })],
                            { icon_only: true },
                        ),
                    ],
                    row_actions: [
                        makeLeafAction('edit', 'Edit'),
                        makeGroupAction('row_group', 'Row Group', [
                            makeLeafAction('duplicate', 'Duplicate'),
                            makeLeafAction('archive', 'Archive', { variant: 'danger' }),
                        ]),
                    ],
                    row_actions_menu: {
                        enabled: true,
                        label: 'Row options',
                        trigger_style: 'ellipsis',
                    },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({ _key: 'r1', cells: { name: 'Alpha' } }),
                    createTableRow({ _key: 'r2', cells: { name: 'Empty ACL' }, _actions: [] }),
                ],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            })

            // Toolbar ellipsis ActionGroup & icon_only leaf action
            const tbMenuBtn = wrapper.find('[data-tabula-header-group] button[data-tabula-action-menu]')
            expect(tbMenuBtn.exists()).toBe(true)
            expect(tbMenuBtn.attributes('aria-haspopup')).toBe('menu')
            expect(tbMenuBtn.findAll('circle').map((c) => c.attributes('cx'))).toEqual(['5', '10', '15'])

            const tbIconLeaf = wrapper.find('[data-tabula-toolbar] button[data-tabula-action="tb_icon"]')
            expect(tbIconLeaf.find('.sr-only').text()).toBe('Quick Add')
            expect(tbIconLeaf.attributes('aria-label')).toBe('Quick Add')

            // Keyboard ArrowDown opens toolbar menu and focuses first menuitem; Escape closes and returns focus
            await tbMenuBtn.trigger('keydown', { key: 'ArrowDown' })
            await nextTick()
            const tbMenu = wrapper.find('[data-tabula-header-group] [role="menu"]')
            expect(tbMenu.exists()).toBe(true)
            const tbItems = tbMenu.findAll('[role="menuitem"]')
            expect(tbItems.length).toBe(2)
            expect(document.activeElement).toBe(tbItems[0]!.element)

            await tbMenu.trigger('keydown', { key: 'ArrowDown' })
            expect(document.activeElement).toBe(tbItems[1]!.element)
            await tbMenu.trigger('keydown', { key: 'ArrowUp' })
            expect(document.activeElement).toBe(tbItems[0]!.element)
            await tbMenu.trigger('keydown', { key: 'Escape' })
            await nextTick()
            expect(wrapper.find('[data-tabula-header-group] [role="menu"]').exists()).toBe(false)
            expect(document.activeElement).toBe(tbMenuBtn.element)

            // BulkBar ellipsis ActionGroup (trigger_style via icon_only: true)
            await wrapper.find('[data-tabula-row="r1"] input[type="checkbox"]').setValue(true)
            const bulkMenuBtn = wrapper.find('[data-tabula-bulk-group] button[data-tabula-action-menu]')
            expect(bulkMenuBtn.exists()).toBe(true)
            expect(bulkMenuBtn.findAll('circle').map((c) => c.attributes('cx'))).toEqual(['5', '10', '15'])
            await bulkMenuBtn.trigger('click')
            expect(wrapper.findAll('[data-tabula-bulk-group] [role="menuitem"]').length).toBe(2)

            // Row actions collapsed into schema.row_actions_menu for r1, omitted when r2._actions is []
            const r1RowMenuBtn = wrapper.find('[data-tabula-row-actions-menu="r1"][data-tabula-action-menu]')
            expect(r1RowMenuBtn.exists()).toBe(true)
            expect(r1RowMenuBtn.attributes('aria-label')).toBe('Row options')
            expect(r1RowMenuBtn.findAll('circle').map((c) => c.attributes('cx'))).toEqual(['5', '10', '15'])
            expect(wrapper.find('[data-tabula-row-actions-menu="r2"]').exists()).toBe(false)

            await r1RowMenuBtn.trigger('click')
            const r1Items = wrapper.findAll('[data-tabula-row="r1"] [role="menuitem"]')
            expect(r1Items.map((b) => b.attributes('data-tabula-action'))).toEqual([
                'edit',
                'duplicate',
                'archive',
            ])
            // Clicking outside closes menu
            document.body.click()
            await nextTick()
            expect(wrapper.find('[data-tabula-row="r1"] [role="menu"]').exists()).toBe(false)

            // Also verify direct ActionGroup with trigger_style='ellipsis' when row_actions_menu is disabled
            const rowGroupPayload = createTablePayload({
                schema: {
                    name: 'row_group_ellipsis',
                    row_actions: [
                        makeGroupAction(
                            'inline_more',
                            'More',
                            [makeLeafAction('view', 'View')],
                            { trigger_style: 'ellipsis' },
                        ),
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [createTableRow({ _key: 'r1', cells: { name: 'Beta' } })],
            })
            const groupWrapper = mount(DataTable, {
                props: { initial: rowGroupPayload, transport: createMockTransport(), options: { syncUrl: false } },
            })
            const rowGroupBtn = groupWrapper.find('[data-tabula-row-action-group] button[data-tabula-action-menu]')
            expect(rowGroupBtn.findAll('circle').map((c) => c.attributes('cx'))).toEqual(['5', '10', '15'])
        })
    })

    describe('4. TruncatedTextCell "i" info button (hover, popover, modal)', () => {
        const longText =
            'This is a remarkably long customer shipping instruction that intentionally exceeds the truncation limit for testing.'

        it('renders "i" info button only when truncated (unless info_button=false) and shows styled tooltip on hover/focus', async () => {
            const shortCell = mountTruncatedCell({
                value: 'Short text',
                componentProps: { max_length: 40 },
            })
            expect(shortCell.find('[data-tabula-truncated-info]').exists()).toBe(false)

            const disabledCell = mountTruncatedCell({
                value: longText,
                componentProps: { max_length: 20, info_button: false },
            })
            expect(disabledCell.find('[data-tabula-truncated-info]').exists()).toBe(false)

            const hoverCell = mountTruncatedCell({
                value: longText,
                componentProps: { max_length: 25, full_text_display: 'hover' },
            })
            const infoBtn = hoverCell.find('[data-tabula-truncated-info]')
            expect(infoBtn.exists()).toBe(true)
            expect(infoBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
            expect(infoBtn.attributes('aria-label')).toBe('Show full text')
            expect(infoBtn.classes()).toContain('min-h-6')
            expect(infoBtn.classes()).toContain('min-w-6')

            await infoBtn.trigger('mouseenter')
            const tooltip = hoverCell.find('[role="tooltip"][data-tabula-truncated-tooltip]')
            expect(tooltip.exists()).toBe(true)
            expect(tooltip.text()).toContain(longText)

            await infoBtn.trigger('mouseleave')
            expect(hoverCell.find('[data-tabula-truncated-tooltip]').exists()).toBe(false)

            await infoBtn.trigger('focus')
            expect(hoverCell.find('[data-tabula-truncated-tooltip]').exists()).toBe(true)
            await infoBtn.trigger('keydown', { key: 'Escape' })
            expect(hoverCell.find('[data-tabula-truncated-tooltip]').exists()).toBe(false)
        })

        it('toggles anchored popover with full text, Copy button, Close, outside click, and Escape', async () => {
            const writeText = vi.fn().mockResolvedValue(undefined)
            Object.defineProperty(navigator, 'clipboard', {
                value: { writeText },
                configurable: true,
            })

            const wrapper = mountTruncatedCell({
                value: longText,
                componentProps: { max_length: 25, full_text_display: 'popover' },
                label: 'Shipping Notes',
            })

            const infoBtn = wrapper.find('[data-tabula-truncated-info]')
            await infoBtn.trigger('click')
            const popover = wrapper.find('[data-tabula-truncated-popover]')
            expect(popover.exists()).toBe(true)
            expect(popover.text()).toContain('Shipping Notes')
            expect(popover.text()).toContain(longText)

            await popover.find('[data-tabula-truncated-copy]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(longText)

            // Outside click closes popover
            document.body.click()
            await nextTick()
            expect(wrapper.find('[data-tabula-truncated-popover]').exists()).toBe(false)

            // Re-open and close with Escape
            await infoBtn.trigger('click')
            expect(wrapper.find('[data-tabula-truncated-popover]').exists()).toBe(true)
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await nextTick()
            expect(wrapper.find('[data-tabula-truncated-popover]').exists()).toBe(false)
        })

        it('opens focus-trapped accessible modal with modal_title, full text, Copy button, and Close button', async () => {
            const writeText = vi.fn().mockResolvedValue(undefined)
            Object.defineProperty(navigator, 'clipboard', {
                value: { writeText },
                configurable: true,
            })

            const wrapper = mountTruncatedCell({
                value: longText,
                componentProps: {
                    max_length: 25,
                    full_text_display: 'modal',
                    modal_title: 'Complete Instruction',
                },
            })

            const infoBtn = wrapper.find('[data-tabula-truncated-info]')
            ;(infoBtn.element as HTMLElement).focus()
            await infoBtn.trigger('click')
            await nextTick()

            const modal = wrapper.find('[data-tabula-truncated-modal]')
            expect(modal.exists()).toBe(true)
            expect(modal.attributes('role')).toBe('dialog')
            expect(modal.attributes('aria-modal')).toBe('true')
            expect(modal.text()).toContain('Complete Instruction')
            expect(modal.text()).toContain(longText)

            await modal.find('[data-tabula-truncated-copy]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(longText)

            await modal.find('[data-tabula-truncated-close]').trigger('click')
            await nextTick()
            expect(wrapper.find('[data-tabula-truncated-modal]').exists()).toBe(false)
        })
    })

    describe('6. Persistent cross-page row pinning & auto-pin selected rows without reducing page row limit', () => {
        it('persists pinned rows across Page 1 -> Page 2 while rendering all 10 Page 2 rows, and cleans up on unpin', async () => {
            const transport = createMockTransport()
            const page1Rows = createOrderRows(1, 10)
            const page2Rows = createOrderRows(2, 10)

            transport.setGetHandler(({ state }) =>
                createTablePayload({
                    schema: {
                        name: 'pinned_persistence',
                        capabilities: { row_pinning: true },
                    },
                    columns: [
                        createColumnSchema({ key: 'name', label: 'Order' }),
                        createColumnSchema({ key: 'status', label: 'Status' }),
                    ],
                    rows: state.page === 2 ? page2Rows : page1Rows,
                    meta: {
                        mode: 'offset',
                        current_page: state.page,
                        per_page: 10,
                        from: (state.page - 1) * 10 + 1,
                        to: state.page * 10,
                        total: 20,
                        last_page: 2,
                    },
                }),
            )

            const initial = createTablePayload({
                schema: {
                    name: 'pinned_persistence',
                    capabilities: { row_pinning: true },
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Order' }),
                    createColumnSchema({ key: 'status', label: 'Status' }),
                ],
                rows: page1Rows,
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 10,
                    total: 20,
                    last_page: 2,
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false } },
            })

            // Pin row-1 on Page 1
            await wrapper.find('[data-tabula-pin-btn="row-1"]').trigger('click')
            expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-pinned')).toBe('top')
            // No duplicate on Page 1: total rendered rows = 10
            expect(wrapper.findAll('tbody tr[data-tabula-row]').length).toBe(10)

            // Navigate to Page 2
            await wrapper.find('[data-tabula-pagination]').findAll('button')[2]!.trigger('click')
            await flushPromises()

            // row-1 remains pinned at top PLUS all 10 Page 2 rows (row-11..row-20) are rendered = 11 rows!
            const page2Rendered = wrapper.findAll('tbody tr[data-tabula-row]')
            expect(page2Rendered.length).toBe(11)
            expect(page2Rendered[0]!.attributes('data-tabula-row')).toBe('row-1')
            expect(page2Rendered[0]!.attributes('data-tabula-row-pinned')).toBe('top')
            expect(page2Rendered.slice(1).map((r) => r.attributes('data-tabula-row'))).toEqual(
                page2Rows.map((r) => r._key),
            )

            // Unpinning removes row-1 cleanly
            await wrapper.find('[data-tabula-pin-btn="row-1"]').trigger('click')
            const afterUnpin = wrapper.findAll('tbody tr[data-tabula-row]')
            expect(afterUnpin.length).toBe(10)
            expect(wrapper.find('[data-tabula-row="row-1"]').exists()).toBe(false)
        })

        it('auto-pins selected rows (and prefill selections) across pages without reducing page row limit, and respects pin_selected_rows: false', async () => {
            const transport = createMockTransport()
            const page1Rows = createOrderRows(1, 10)
            const page2Rows = createOrderRows(2, 10)

            transport.setGetHandler(({ state }) =>
                createTablePayload({
                    schema: {
                        name: 'auto_pin_select',
                        capabilities: { row_selection: true },
                    },
                    columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                    rows: state.page === 2 ? page2Rows : page1Rows,
                    meta: {
                        mode: 'offset',
                        current_page: state.page,
                        per_page: 10,
                        from: (state.page - 1) * 10 + 1,
                        to: state.page * 10,
                        total: 20,
                        last_page: 2,
                    },
                }),
            )

            const initial = createTablePayload({
                schema: {
                    name: 'auto_pin_select',
                    capabilities: { row_selection: true },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: page1Rows,
                dynamic: {
                    prefill: {
                        selected_keys: ['row-1'],
                    },
                },
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 10,
                    total: 20,
                    last_page: 2,
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false } },
            })

            // Pre-selected row-1 is auto-pinned immediately with badge + tint, deduplicated on Page 1
            const prePinnedTr = wrapper.find('[data-tabula-row="row-1"]')
            expect(prePinnedTr.attributes('data-tabula-row-pinned')).toBe('top')
            expect(prePinnedTr.classes()).toContain('bg-tabula-accent/5')
            expect(prePinnedTr.find('[data-tabula-selected-pin-badge]').text()).toBe('Selected')
            expect(wrapper.findAll('tbody tr[data-tabula-row="row-1"]').length).toBe(1)

            // Also select row-2 on Page 1
            await wrapper.find('[data-tabula-row="row-2"] input[type="checkbox"]').setValue(true)
            expect(wrapper.find('[data-tabula-row="row-2"]').attributes('data-tabula-row-pinned')).toBe('top')
            expect(wrapper.findAll('tbody tr[data-tabula-row]').length).toBe(10)

            // Paginate to Page 2: 2 selected/pinned rows at top PLUS all 10 Page 2 rows = 12 rendered rows!
            await wrapper.find('[data-tabula-pagination]').findAll('button')[2]!.trigger('click')
            await flushPromises()

            const page2Rendered = wrapper.findAll('tbody tr[data-tabula-row]')
            expect(page2Rendered.length).toBe(12)
            expect(page2Rendered[0]!.attributes('data-tabula-row')).toBe('row-1')
            expect(page2Rendered[1]!.attributes('data-tabula-row')).toBe('row-2')
            expect(page2Rendered.slice(2).map((r) => r.attributes('data-tabula-row'))).toEqual(
                page2Rows.map((r) => r._key),
            )

            // Unchecking row-1 removes it cleanly while row-2 remains pinned
            await wrapper.find('[data-tabula-row="row-1"] input[type="checkbox"]').setValue(false)
            expect(wrapper.findAll('tbody tr[data-tabula-row]').length).toBe(11)
            expect(wrapper.find('[data-tabula-row="row-1"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-row="row-2"]').exists()).toBe(true)

            // Verify pin_selected_rows: false disables auto-pinning
            const noAutoPinPayload = createTablePayload({
                schema: {
                    name: 'no_auto_pin',
                    capabilities: { row_selection: true },
                    selection: {
                        enabled: true,
                        select_all_matching: true,
                        summaries: [],
                        match_columns: [],
                        match_reason: null,
                        pin_selected_rows: false,
                    },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: [createTableRow({ _key: 'r1', cells: { name: 'A' } })],
            })
            const noPinWrapper = mount(DataTable, {
                props: { initial: noAutoPinPayload, transport: createMockTransport(), options: { syncUrl: false } },
            })
            await noPinWrapper.find('[data-tabula-row="r1"] input[type="checkbox"]').setValue(true)
            expect(noPinWrapper.find('[data-tabula-row="r1"]').attributes('data-tabula-row-pinned')).toBeUndefined()
            expect(noPinWrapper.find('[data-tabula-selected-pin-badge]').exists()).toBe(false)
        })
    })

    describe('7. Separate web page pagination history (url_history_mode: push | replace)', () => {
        it('pushes real browser history entries in UrlStateCoordinator & refetches on Back/Forward popstate', async () => {
            const pushSpy = vi.spyOn(window.history, 'pushState')

            const transport = createMockTransport()
            transport.setGetHandler(({ state }) =>
                createTablePayload({
                    schema: { name: 'history_orders', url_history_mode: 'push' },
                    columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                    rows: [createTableRow({ _key: `p${state.page}`, cells: { name: `Page ${state.page}` } })],
                    meta: {
                        mode: 'offset',
                        current_page: state.page,
                        per_page: 10,
                        from: 1,
                        to: 1,
                        total: 30,
                        last_page: 3,
                    },
                }),
            )

            const initial = createTablePayload({
                schema: {
                    name: 'history_orders',
                    url_history_mode: 'push',
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: [createTableRow({ _key: 'p1', cells: { name: 'Page 1' } })],
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 1,
                    total: 30,
                    last_page: 3,
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: true } },
            })

            // Navigating Page 1 -> Page 2 uses pushState rather than replaceState
            pushSpy.mockClear()

            await wrapper.find('[data-tabula-pagination]').findAll('button')[2]!.trigger('click')
            await flushPromises()

            expect(pushSpy).toHaveBeenCalled()
            expect(window.location.search).toContain('page=2')
            expect(wrapper.text()).toContain('Page 2')

            // Navigate Back (simulated browser Back button changing URL back to '/')
            History.prototype.replaceState.call(window.history, null, '', '/')
            window.dispatchEvent(new PopStateEvent('popstate'))
            await flushPromises()

            expect(transport.getCalls.some((c) => c.state.page === 1)).toBe(true)
            expect(wrapper.text()).toContain('Page 1')

            // Also verify direct UrlStateCoordinator honor of 'push' vs 'replace'
            pushSpy.mockClear()
            urlStateCoordinator.sync(
                { ...initial.state, page: 3 },
                initial.schema,
                { historyMode: 'push' },
            )
            expect(pushSpy).toHaveBeenCalledTimes(1)
            expect(window.location.search).toContain('page=3')

            const replaceSpy = vi.spyOn(window.history, 'replaceState')
            replaceSpy.mockClear()
            urlStateCoordinator.sync(
                { ...initial.state, page: 4 },
                initial.schema,
                { historyMode: 'replace' },
            )
            expect(replaceSpy).toHaveBeenCalledTimes(1)
            expect(window.location.search).toContain('page=4')
        })

        it('passes replace: false to Inertia router.get when url_history_mode is push and replace: true by default', async () => {
            const httpClient = createDefaultHttpClient()
            const pushInitial = createTablePayload({
                schema: {
                    name: 'inertia_push',
                    transport: 'inertia',
                    inertia_prop: 'orders',
                    url_history_mode: 'push',
                },
                endpoints: { page: '/orders' },
            })
            const replaceInitial = createTablePayload({
                schema: {
                    name: 'inertia_replace',
                    transport: 'inertia',
                    inertia_prop: 'orders',
                },
                endpoints: { page: '/orders' },
            })

            const transport = createInertiaTransport()
            const pushScope = effectScope()
            const pushQuery = ref({ ...pushInitial.state })
            pushScope.run(() => {
                transport.connect({
                    initial: pushInitial,
                    queryState: pushQuery,
                    schema: computed(() => pushInitial.schema),
                    endpoints: computed(() => pushInitial.endpoints),
                    schemaHash: ref(pushInitial.schema_hash),
                    httpClient,
                })
            })
            const replaceScope = effectScope()
            const replaceQuery = ref({ ...replaceInitial.state })
            replaceScope.run(() => {
                transport.connect({
                    initial: replaceInitial,
                    queryState: replaceQuery,
                    schema: computed(() => replaceInitial.schema),
                    endpoints: computed(() => replaceInitial.endpoints),
                    schemaHash: ref(replaceInitial.schema_hash),
                    httpClient,
                })
            })

            pushQuery.value = { ...pushInitial.state, page: 2 }
            replaceQuery.value = { ...replaceInitial.state, page: 2 }

            await nextTick()
            expect(mockRouter.get).toHaveBeenCalledTimes(2)
            expect(mockRouter.get.mock.calls[0]?.[2]).toMatchObject({ replace: false })
            expect(mockRouter.get.mock.calls[1]?.[2]).toMatchObject({ replace: true })
            pushScope.stop()
            replaceScope.stop()
        })
    })

    describe('8. Date-based pagination & chronological sorting for Calendar and Timeline views', () => {
        it('replaces numeric pagination with date-window pagination, fetches prev/next windows, and sorts Calendar events chronologically', async () => {
            const transport = createMockTransport()
            transport.setGetHandler(({ state }) => {
                if (state.date_start === '2026-11-01') {
                    return {
                        ...createTablePayload({
                            columns: [
                                createColumnSchema({ key: 'title', label: 'Event' }),
                                createColumnSchema({ key: 'scheduled_at', label: 'When' }),
                            ],
                            rows: [
                                createTableRow({
                                    _key: 'nov_ev',
                                    cells: { title: 'November Townhall', scheduled_at: '2026-11-10T10:00:00Z' },
                                }),
                            ],
                            meta: {
                                mode: 'offset',
                                current_page: 1,
                                per_page: 25,
                                from: 1,
                                to: 1,
                                total: 1,
                                last_page: 1,
                                date_window: {
                                    period: 'month',
                                    date_column: 'scheduled_at',
                                    start: '2026-11-01',
                                    end: '2026-11-30',
                                    prev_start: '2026-10-01',
                                    prev_end: '2026-10-31',
                                    next_start: '2026-12-01',
                                    next_end: '2026-12-31',
                                    label: 'November 2026',
                                },
                            },
                        }),
                        schema: null,
                    }
                }
                return {
                    ...createTablePayload({
                        columns: [
                            createColumnSchema({ key: 'title', label: 'Event' }),
                            createColumnSchema({ key: 'scheduled_at', label: 'When' }),
                        ],
                        rows: [],
                        meta: {
                            mode: 'offset',
                            current_page: 1,
                            per_page: 25,
                            from: 0,
                            to: 0,
                            total: 0,
                            last_page: 1,
                            date_window: {
                                period: state.date_period ?? 'month',
                                date_column: 'scheduled_at',
                                start: state.date_start ?? '2027-01-01',
                                end: state.date_end ?? '2027-01-31',
                                prev_start: '2026-12-01',
                                prev_end: '2026-12-31',
                                next_start: '2027-02-01',
                                next_end: '2027-02-28',
                                label: 'January 2027',
                            },
                        },
                    }),
                    schema: null,
                }
            })

            const initial = createTablePayload({
                schema: {
                    name: 'events_cal',
                    view_modes: [
                        {
                            key: 'calendar',
                            label: 'Calendar',
                            icon: 'calendar',
                            component: 'tabula:view-calendar',
                            default: true,
                            props: {
                                date_column: 'scheduled_at',
                                title_column: 'title',
                            },
                        },
                        {
                            key: 'table',
                            label: 'Table',
                            icon: 'columns',
                            component: 'tabula:view-table',
                            default: false,
                            props: {},
                        },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'title', label: 'Event' }),
                    createColumnSchema({
                        key: 'scheduled_at',
                        label: 'When',
                        component: { name: 'tabula:date', props: {}, interactions: [] },
                    }),
                ],
                // Deliberately given in reverse chronological order on 2026-12-15
                rows: [
                    createTableRow({
                        _key: 'ev_evening',
                        cells: { title: 'Evening Wrap', scheduled_at: '2026-12-15T18:00:00Z' },
                    }),
                    createTableRow({
                        _key: 'ev_morning',
                        cells: { title: 'Morning Standup', scheduled_at: '2026-12-15T08:30:00Z' },
                    }),
                ],
                state: { mode: 'calendar', now: '2026-12-06T00:00:00Z' },
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 25,
                    from: 1,
                    to: 2,
                    total: 2,
                    last_page: 4,
                    date_window: {
                        period: 'month',
                        date_column: 'scheduled_at',
                        start: '2026-12-01',
                        end: '2026-12-31',
                        prev_start: '2026-11-01',
                        prev_end: '2026-11-30',
                        next_start: '2027-01-01',
                        next_end: '2027-01-31',
                        label: 'December 2026',
                    },
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Numeric "Page 1 of 4" is hidden; date pagination controls render
            const pagination = wrapper.find('[data-tabula-pagination]')
            expect(pagination.text()).not.toContain('Page 1 of 4')
            const datePagination = pagination.find('[data-tabula-date-pagination]')
            expect(datePagination.exists()).toBe(true)
            expect(datePagination.find('[data-tabula-date-label]').text()).toBe('December 2026')

            // Calendar events on 2026-12-15 are sorted chronologically (Morning Standup before Evening Wrap)
            const dayEvents = wrapper
                .findAll('[data-tabula-calendar-day="2026-12-15"] [data-tabula-calendar-event]')
                .map((el) => el.attributes('data-tabula-calendar-event'))
            expect(dayEvents).toEqual(['ev_morning', 'ev_evening'])

            // Clicking Previous in pagination triggers backend fetch with Nov 2026 date window & updates CalendarView
            await datePagination.find('[data-tabula-date-prev]').trigger('click')
            await flushPromises()

            expect(transport.getCalls.at(-1)?.state).toMatchObject({
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
            })
            expect(wrapper.find('[data-tabula-date-label]').text()).toBe('November 2026')
            expect(wrapper.find('[data-tabula-calendar-title]').text()).toBe('November 2026')
            expect(wrapper.find('[data-tabula-calendar-day="2026-11-10"]').text()).toContain(
                'November Townhall',
            )

            // CalendarView Next & Today buttons also dispatch date window fetches
            await wrapper.find('[data-tabula-calendar-next]').trigger('click')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state.date_start).toBe('2026-12-01')

            // Period switcher in date pagination updates query date_period
            await datePagination.find('[data-tabula-date-period="week"]').trigger('click')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state.date_period).toBe('week')

            // Switching back to standard 'table' view restores numeric pagination
            await wrapper.find('[data-tabula-view-mode="table"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-date-pagination]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-pagination]').text()).toContain('Page 1')
        })

        it('chronologically sorts TimelineView (vertical & horizontal Gantt) and syncs header date navigation', async () => {
            const transport = createMockTransport()
            const initial = createTablePayload({
                schema: {
                    name: 'timeline_orders',
                    view_modes: [
                        {
                            key: 'timeline',
                            label: 'Timeline',
                            icon: 'clock',
                            component: 'tabula:view-timeline',
                            default: true,
                            props: {
                                date_column: 'starts_at',
                                end_date_column: 'ends_at',
                                title_column: 'title',
                                orientation: 'vertical',
                            },
                        },
                        {
                            key: 'gantt',
                            label: 'Gantt',
                            icon: 'clock',
                            component: 'tabula:view-timeline',
                            default: false,
                            props: {
                                start_date_column: 'starts_at',
                                end_date_column: 'ends_at',
                                title_column: 'title',
                                orientation: 'horizontal',
                            },
                        },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'title', label: 'Milestone' }),
                    createColumnSchema({ key: 'starts_at', label: 'Start' }),
                    createColumnSchema({ key: 'ends_at', label: 'End' }),
                ],
                rows: [
                    createTableRow({
                        _key: 'undated',
                        cells: { title: 'Backlog Item', starts_at: null, ends_at: null },
                    }),
                    createTableRow({
                        _key: 'late',
                        cells: { title: 'Launch', starts_at: '2026-12-20', ends_at: '2026-12-25' },
                    }),
                    createTableRow({
                        _key: 'early',
                        cells: { title: 'Spec', starts_at: '2026-12-03', ends_at: '2026-12-10' },
                    }),
                ],
                state: { mode: 'timeline', now: '2026-12-06T00:00:00Z' },
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 25,
                    from: 1,
                    to: 3,
                    total: 3,
                    last_page: 2,
                    date_window: {
                        period: 'month',
                        date_column: 'starts_at',
                        start: '2026-12-01',
                        end: '2026-12-31',
                        prev_start: '2026-11-01',
                        prev_end: '2026-11-30',
                        next_start: '2027-01-01',
                        next_end: '2027-01-31',
                        label: 'December 2026',
                    },
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Vertical timeline buckets appear chronologically with undated last
            const bucketKeys = wrapper
                .findAll('[data-tabula-timeline-bucket]')
                .map((el) => el.attributes('data-tabula-timeline-bucket'))
            expect(bucketKeys).toEqual(['2026-12-03', '2026-12-20', 'undated'])

            // Numeric pagination hidden & timeline controls synced
            expect(wrapper.find('[data-tabula-date-pagination]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-timeline-title]').text()).toBe('December 2026')

            await wrapper.find('[data-tabula-timeline-next]').trigger('click')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state).toMatchObject({
                date_start: '2027-01-01',
                date_end: '2027-01-31',
                date_period: 'month',
            })

            // Horizontal Gantt mode also renders bars chronologically (early before late)
            await wrapper.find('[data-tabula-view-mode="gantt"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            const ganttRowKeys = wrapper
                .findAll('[data-tabula-timeline-mode="horizontal"] [data-tabula-row]')
                .map((el) => el.attributes('data-tabula-row'))
            expect(ganttRowKeys).toEqual(['early', 'late'])
        })

        it('supports useServerTable date window helpers directly', async () => {
            const transport = createMockTransport()
            const initial = createTablePayload({
                schema: {
                    name: 'custom_date_view',
                    view_modes: [
                        {
                            key: 'agenda',
                            label: 'Agenda',
                            icon: 'calendar',
                            component: 'tabula:view-list',
                            default: true,
                            date_paginated: true,
                            props: {},
                        },
                    ],
                },
                state: { mode: 'agenda', now: '2026-12-06T00:00:00Z' },
            })

            const scope = effectScope()
            let state!: ReturnType<typeof useServerTable>
            scope.run(() => {
                state = useServerTable(initial, { transport, syncUrl: false })
            })

            expect(state.isDatePaginated.value).toBe(true)
            state.goToTodayDateWindow('quarter')
            await flushPromises()
            expect(state.queryState.value.date_start).toBe('2026-10-01')
            expect(state.queryState.value.date_end).toBe('2026-12-31')
            expect(state.queryState.value.date_period).toBe('quarter')

            state.nextDateWindow()
            await flushPromises()
            expect(state.queryState.value.date_start).toBe('2027-01-01')
            expect(state.queryState.value.date_end).toBe('2027-03-31')

            state.previousDateWindow()
            await flushPromises()
            expect(state.queryState.value.date_start).toBe('2026-10-01')
            expect(state.queryState.value.date_end).toBe('2026-12-31')

            scope.stop()
        })
    })
})

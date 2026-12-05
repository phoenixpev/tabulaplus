import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, h } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGlobalSearch from '../../resources/js/components/TableGlobalSearch.vue'
import { isSameOriginSafeUrl } from '../../resources/js/headless'
import { useRowLocking } from '../../resources/js/composables/useRowLocking'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TabulaEchoChannel, TabulaEchoClient } from '../../resources/js/types/components'
import type { ActionSchema } from '../../resources/js/types/schema'

const inertiaBeforeListeners = new Set<() => boolean | void>()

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
            on: vi.fn((eventName: string, callback: () => boolean | void) => {
                if (eventName === 'before') {
                    inertiaBeforeListeners.add(callback)
                }
                return () => {
                    inertiaBeforeListeners.delete(callback)
                }
            }),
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

function makeRowAction(key: string, label: string): ActionSchema {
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

describe('M5.3, M5.4 & M6: Batch Edit, Pinning, Command Palette, Federated Search, Locks, Echo, Reordering, Context Menu, Clipboard & Compare Modal', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        inertiaBeforeListeners.clear()
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: true,
        })
        if ('Echo' in window) {
            delete (window as { Echo?: unknown }).Echo
        }
    })

    it('stages batch cell edits, saves atomically, handles offline recovery non-destructively, and manages navigation guards', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'batch_orders',
                capabilities: { batch_cell_editing: true },
            },
            columns: [
                createColumnSchema({
                    key: 'customer',
                    label: 'Customer',
                    component: {
                        name: 'tabula:editable-text',
                        props: {},
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:select',
                        props: {
                            options: [
                                { value: 'pending', label: 'Pending' },
                                { value: 'approved', label: 'Approved' },
                            ],
                        },
                        interactions: [{ name: 'update' }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'b1',
                    _version: 'v1',
                    cells: { customer: 'Acme', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
                createTableRow({
                    _key: 'b2',
                    _version: 'v1',
                    cells: { customer: 'Beta', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
            ],
        })

        const confirmMock = vi.fn().mockReturnValue(false)
        Object.defineProperty(window, 'confirm', {
            configurable: true,
            value: confirmMock,
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        // Enable Batch edit mode
        await wrapper.find('[data-tabula-batch-toggle]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-bar]').exists()).toBe(true)

        // Edit row b1 customer via EditableTextCell
        const editTrigger = wrapper.find('[data-tabula-row="b1"] [data-tabula-editable-trigger]')
        await editTrigger.trigger('click')
        const inlineInput = wrapper.find('[data-tabula-row="b1"] input[type="text"]')
        await inlineInput.setValue('Acme Updated')
        await inlineInput.trigger('keydown', { key: 'Enter' })

        // Edit row b2 status via SelectCell
        await wrapper.find('[data-tabula-row="b2"] select').setValue('approved')

        // Staged locally — zero POST calls yet!
        expect(transport.setCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('2 unsaved changes')
        expect(
            wrapper.find('[data-tabula-row="b1"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)

        // Verify navigation guard prevents accidental Inertia navigation while dirty
        expect(inertiaBeforeListeners.size).toBe(1)
        const hook = Array.from(inertiaBeforeListeners)[0]
        expect(hook?.()).toBe(false)
        expect(confirmMock).toHaveBeenCalledTimes(1)

        // Simulate offline failure on Save -> keeps dirty cells & shows offline banner with Retry
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: false,
        })
        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-offline-banner]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('2 unsaved changes')

        // Come back online and Retry -> single atomic batch POST
        Object.defineProperty(window.navigator, 'onLine', {
            configurable: true,
            value: true,
        })
        transport.enqueueSetResponse({
            ok: true,
            count: 2,
            updated_rows: [
                createTableRow({
                    _key: 'b1',
                    _version: 'v2',
                    cells: { customer: 'Acme Updated', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
                createTableRow({
                    _key: 'b2',
                    _version: 'v2',
                    cells: { customer: 'Beta', status: 'approved' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
            ],
        })

        await wrapper.find('[data-tabula-batch-retry]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'batch_component_interaction',
            changes: expect.arrayContaining([
                expect.objectContaining({ row_key: 'b1', column: 'customer', payload: { value: 'Acme Updated' } }),
                expect.objectContaining({ row_key: 'b2', column: 'status', payload: { value: 'approved' } }),
            ]),
        })
        expect(inertiaBeforeListeners.size).toBe(0)

        // Verify Discard clears unsaved changes and releases navigation guard
        await wrapper.find('[data-tabula-row="b1"] [data-tabula-editable-trigger]').trigger('click')
        const inlineInput2 = wrapper.find('[data-tabula-row="b1"] input[type="text"]')
        await inlineInput2.setValue('Temp Draft')
        await inlineInput2.trigger('keydown', { key: 'Enter' })
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('1 unsaved change')
        expect(inertiaBeforeListeners.size).toBe(1)

        const unloadEvent = new Event('beforeunload', { cancelable: true })
        window.dispatchEvent(unloadEvent)
        expect(unloadEvent.defaultPrevented).toBe(true)

        await wrapper.find('[data-tabula-batch-discard]').trigger('click')
        expect(inertiaBeforeListeners.size).toBe(0)
        wrapper.unmount()
    })

    it('pins server _pinned rows and toggles local row pinning, and opens Cmd+K TableCommandPalette', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'ops_orders',
                capabilities: { row_pinning: true, keyboard_navigation: true },
                command_palette: true,
                column_sets: [{ key: 'minimal', label: 'Minimal View', columns: ['order_number'] }],
                header_actions: [makeRowAction('sync_all', 'Sync Inventory')],
            },
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #' }),
                createColumnSchema({ key: 'note', label: 'Note' }),
            ],
            rows: [
                createTableRow({ _key: 'p1', cells: { order_number: 'ORD-1', note: 'Normal' } }),
                createTableRow({
                    _key: 'p2',
                    _pinned: 'bottom',
                    cells: { order_number: 'ORD-2', note: 'Escalated' },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        expect(wrapper.find('[data-tabula-row="p2"]').attributes('data-tabula-row-pinned')).toBe(
            'bottom',
        )

        // Locally pin p1 to top
        await wrapper.find('[data-tabula-pin-btn="p1"]').trigger('click')
        expect(wrapper.find('[data-tabula-row="p1"]').attributes('data-tabula-row-pinned')).toBe(
            'top',
        )

        // Open Command Palette with Ctrl+K, filter to 'Sync Inventory' and run with Enter
        await wrapper.find('[data-tabula-table="ops_orders"]').trigger('keydown', {
            key: 'k',
            ctrlKey: true,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const paletteInput = wrapper.find('[data-tabula-command-palette-input]')
        expect(paletteInput.exists()).toBe(true)
        await paletteInput.setValue('Sync Inventory')
        await paletteInput.trigger('keydown', { key: 'Enter' })
        await flushPromises()

        expect(transport.actionCalls).toHaveLength(1)
        expect(transport.actionCalls[0]?.payload).toMatchObject({
            scope: 'table',
            action: 'sync_all',
        })
        wrapper.unmount()
    })

    it('dispatches federated search across subscribed tables via TableGlobalSearch and updates match counts', async () => {
        const t1 = createMockTransport()
        const t2 = createMockTransport()

        const ordersPayload = createTablePayload({
            schema: { name: 'orders', search: { placeholder: 'Search', debounce_ms: 0, min_length: 1, max_length: 100 } },
            columns: [createColumnSchema({ key: 'num', label: 'Num' })],
            rows: [
                createTableRow({ _key: 'o1', cells: { num: 'ORD-1' } }),
                createTableRow({ _key: 'o2', cells: { num: 'ORD-2' } }),
            ],
            meta: { total: 2 },
        })
        const customersPayload = createTablePayload({
            schema: { name: 'customers', search: { placeholder: 'Search', debounce_ms: 0, min_length: 1, max_length: 100 } },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [createTableRow({ _key: 'c1', cells: { name: 'Acme' } })],
            meta: { total: 1 },
        })

        const Host = defineComponent({
            setup() {
                return () =>
                    h('div', [
                        h(TableGlobalSearch, {
                            tables: ['orders', 'customers'],
                            debounceMs: 0,
                        }),
                        h(DataTable, {
                            initial: ordersPayload,
                            transport: t1,
                            options: { syncUrl: false },
                        }),
                        h(DataTable, {
                            initial: customersPayload,
                            transport: t2,
                            options: { syncUrl: false },
                        }),
                    ])
            },
        })

        vi.useFakeTimers()
        const wrapper = mount(Host)
        await flushPromises()

        expect(wrapper.find('[data-tabula-global-search-count="orders"]').text()).toContain('2')
        expect(wrapper.find('[data-tabula-global-search-count="customers"]').text()).toContain('1')

        t1.enqueueGetResponse(
            createTablePayload({
                schema: ordersPayload.schema,
                columns: ordersPayload.schema.columns,
                rows: ordersPayload.data,
                meta: { total: 5 },
            }),
        )
        t2.enqueueGetResponse(
            createTablePayload({
                schema: customersPayload.schema,
                columns: customersPayload.schema.columns,
                rows: customersPayload.data,
                meta: { total: 3 },
            }),
        )

        await wrapper.find('input[data-tabula-global-search]').setValue('acme')
        vi.advanceTimersByTime(10)
        await flushPromises()

        expect(t1.getCalls.at(-1)?.state.search).toBe('acme')
        expect(t2.getCalls.at(-1)?.state.search).toBe('acme')
        expect(wrapper.find('[data-tabula-global-search-count="orders"]').text()).toContain('5')
        expect(wrapper.find('[data-tabula-global-search-count="customers"]').text()).toContain('3')
    })

    it('handles lockOnEdit badges, blocking, heartbeat, CSRF sendBeacon cleanup, and Echo Broadcast modes (Banner, AutoRefresh, PatchRow)', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const sendBeaconMock = vi.fn().mockReturnValue(true)
        Object.defineProperty(window.navigator, 'sendBeacon', {
            configurable: true,
            value: sendBeaconMock,
        })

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
            private: vi.fn().mockReturnValue(echoChannel),
            leave: vi.fn(),
        }

        const payload = createTablePayload({
            schema: {
                name: 'collab_orders',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                },
                lock_config: {
                    ttl_seconds: 60,
                    heartbeat_seconds: 10,
                    block_other_editors: true,
                },
                broadcast: {
                    channel: 'private:orders',
                    events: ['.OrderUpdated'],
                    mode: 'banner',
                },
                row_actions: [makeRowAction('approve', 'Approve')],
            },
            columns: [createColumnSchema({ key: 'num', label: 'Order #' })],
            rows: [
                createTableRow({
                    _key: 'lk1',
                    _ref: 'ref_lk1',
                    cells: { num: 'ORD-1' },
                }),
                createTableRow({
                    _key: 'lk2',
                    _ref: 'ref_lk2',
                    cells: { num: 'ORD-2' },
                    _locked_by: {
                        user_id: 99,
                        name: 'Jane',
                        expires_at: '2026-01-01T00:01:00Z',
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, echo: echoClient },
            },
        })

        // 1. Lock indicator badge & action disabled on row locked by Jane
        expect(wrapper.find('[data-tabula-row-lock="lk2"]').text()).toContain('Editing: Jane')
        expect(wrapper.find('[data-tabula-row="lk2"]').attributes('data-tabula-row-locked')).toBe(
            'true',
        )
        expect(
            wrapper.find('[data-tabula-row="lk2"] [data-tabula-action="approve"]').attributes('disabled'),
        ).toBeDefined()

        // 2. Expanding lk1 acquires lock, ticks heartbeat, and sends CSRF-safe sendBeacon on beforeunload
        transport.enqueueSetResponse({ ok: true, locked_by: null, release_url: '/unlock/lk1' })
        transport.enqueueRowDetailsResponse({ row_key: 'lk1', sections: [], actions: [] })
        transport.enqueueSetResponse({ ok: true }) // heartbeat

        await wrapper.find('[data-tabula-expand-btn="lk1"]').trigger('click')
        await flushPromises()
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'acquire_lock',
            row_key: 'lk1',
        })

        vi.advanceTimersByTime(10000)
        await flushPromises()
        expect(transport.setCalls[1]?.payload).toEqual({
            operation: 'heartbeat_lock',
            row_key: 'lk1',
        })

        window.dispatchEvent(new Event('beforeunload'))
        expect(sendBeaconMock).toHaveBeenCalledWith('/unlock/lk1')

        // 3. Echo Broadcast Banner mode triggers <TableRealtimeBanner>
        const orderListeners = channelListeners.get('.OrderUpdated') ?? []
        expect(orderListeners.length).toBeGreaterThan(0)
        orderListeners[0]?.({})
        orderListeners[0]?.({})
        await vi.dynamicImportSettled()
        await flushPromises()

        const banner = wrapper.find('[data-tabula-realtime-banner]')
        expect(banner.exists()).toBe(true)
        expect(banner.text()).toContain('2 new updates available')

        await banner.find('[data-tabula-realtime-refresh]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-realtime-banner]').exists()).toBe(false)
        expect(transport.refreshCalls.length).toBeGreaterThanOrEqual(1)

        // 4. PatchRow mode updates matching _ref row and flashes it
        transport.enqueueGetResponse({
            ...payload,
            schema: {
                ...payload.schema,
                broadcast: {
                    channel: 'private:orders',
                    events: ['.OrderUpdated'],
                    mode: 'patch_row',
                },
            },
        })
        await wrapper.find('[data-tabula-row="lk1"]').trigger('click')
        await flushPromises()

        // Force schema to patch_row on initial wrapper by mounting dedicated patch_row instance
        const patchTransport = createMockTransport()
        const patchPayload = createTablePayload({
            schema: {
                name: 'patch_orders',
                broadcast: {
                    channel: 'private:patch',
                    events: ['.OrderUpdated'],
                    mode: 'patch_row',
                },
            },
            columns: [createColumnSchema({ key: 'num', label: 'Order #' })],
            rows: [createTableRow({ _key: 'pr1', _ref: 'stable_ref_1', cells: { num: 'Before' } })],
        })
        channelListeners.clear()
        const patchWrapper = mount(DataTable, {
            props: {
                initial: patchPayload,
                transport: patchTransport,
                options: { syncUrl: false, echo: echoClient },
            },
        })

        channelListeners.get('.OrderUpdated')?.[0]?.({
            _ref: 'stable_ref_1',
            row: createTableRow({ _key: 'server_k', _ref: 'stable_ref_1', cells: { num: 'Patched!' } }),
        })
        await flushPromises()
        expect(patchWrapper.find('[data-tabula-row="pr1"]').text()).toContain('Patched!')
        expect(patchWrapper.find('[data-tabula-row="pr1"]').attributes('data-tabula-row-flash')).toBe(
            'updated',
        )

        // 5. Missing window.Echo & auto_refresh pausing while unsaved edits exist
        const noEchoWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: {
                        name: 'no_echo_orders',
                        broadcast: {
                            channel: 'private:missing',
                            events: ['.OrderUpdated'],
                            mode: 'banner',
                        },
                    },
                    columns: [createColumnSchema({ key: 'num', label: 'Order #' })],
                    rows: [createTableRow({ _key: 'ne1', cells: { num: 'Safe' } })],
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        expect(noEchoWrapper.find('[data-tabula-row="ne1"]').exists()).toBe(true)
        noEchoWrapper.unmount()

        // auto_refresh debounce 1500ms
        channelListeners.clear()
        const autoTransport = createMockTransport()
        const autoWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: {
                        name: 'auto_echo_orders',
                        capabilities: { batch_cell_editing: true },
                        broadcast: {
                            channel: 'private:auto',
                            events: ['.OrderUpdated'],
                            mode: 'auto_refresh',
                        },
                    },
                    columns: [createColumnSchema({ key: 'num', label: 'Order #' })],
                    rows: [createTableRow({ _key: 'ae1', cells: { num: 'Auto' } })],
                }),
                transport: autoTransport,
                options: { syncUrl: false, echo: echoClient },
            },
        })
        channelListeners.get('.OrderUpdated')?.[0]?.({})
        vi.advanceTimersByTime(1400)
        expect(autoTransport.refreshCalls).toHaveLength(0)
        vi.advanceTimersByTime(150)
        await flushPromises()
        expect(autoTransport.refreshCalls).toHaveLength(1)
        autoWrapper.unmount()
        patchWrapper.unmount()
        wrapper.unmount()
    })

    it('supports reorderable rows, FilterPresets, ContextMenu yield rules, deep-links (?highlight=/?open=), and M5.4/M6 actions', async () => {
        const transport = createMockTransport()
        const writeClipboard = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(window.navigator, 'clipboard', {
            configurable: true,
            value: { writeText: writeClipboard },
        })

        window.history.replaceState(null, '', '/?highlight=r2&open=r_offpage')

        transport.enqueueRowDetailsResponse({
            row_key: 'r_offpage',
            heading: 'Deep-Linked Record',
            sections: [{ key: 's', type: 'key_value', data: { Reference: 'OFF-99' } }],
            actions: [],
        })
        transport.enqueueSetResponse({ ok: true })

        const compareAction: ActionSchema = {
            key: 'compare',
            label: 'Compare Rows',
            icon: null,
            type: 'frontend',
            variant: 'secondary',
            confirm: null,
            fields: [],
            route: null,
            frontend: { event: 'tabula:compare-rows', data: {} },
            modal: null,
        }

        const copyRowMetaAction: ActionSchema = {
            key: 'copy_id',
            label: 'Copy ID',
            icon: null,
            type: 'frontend',
            variant: 'secondary',
            confirm: null,
            fields: [],
            route: null,
            frontend: { event: 'tabula:clipboard', data: {} },
            modal: null,
        }

        const filterByCustomerAction: ActionSchema = {
            key: 'filter_same',
            label: 'Same Customer',
            icon: null,
            type: 'frontend',
            variant: 'secondary',
            confirm: null,
            fields: [],
            route: null,
            frontend: { event: 'tabula:filter-by-row', data: { column: 'customer' } },
            modal: null,
        }

        const unsafePrintAction: ActionSchema = {
            key: 'bad_print',
            label: 'Unsafe Print',
            icon: null,
            type: 'frontend',
            variant: 'secondary',
            confirm: null,
            fields: [],
            route: null,
            frontend: { event: 'tabula:print-row', data: { url: 'javascript:alert(1)' } },
            modal: null,
        }

        const payload = createTablePayload({
            schema: {
                name: 'power_orders',
                capabilities: {
                    reorderable: true,
                    context_menu: true,
                    row_selection: true,
                    clipboard_copy: true,
                    row_expanding: true,
                },
                reorder_config: { column: 'sort_order', allow_while_filtered: false },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'slide_over',
                },
                filter_presets: [
                    { key: 'overdue', label: 'Overdue' },
                    { key: 'high_value', label: 'High Value' },
                ],
                row_actions: [copyRowMetaAction, filterByCustomerAction, unsafePrintAction],
                bulk_actions: [compareAction],
            },
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #' }),
                createColumnSchema({ key: 'customer', label: 'Customer' }),
                createColumnSchema({
                    key: 'secret',
                    label: 'Secret Card',
                    component: {
                        name: 'tabula:masked-text',
                        props: { revealable: true },
                        interactions: [{ name: 'reveal' }],
                    },
                }),
                createColumnSchema({
                    key: 'hidden_col',
                    label: 'Hidden Col',
                    hidden_by_default: true,
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: {
                        order_number: 'ORD-10',
                        customer: 'Acme',
                        secret: '••••1234',
                        hidden_col: 'PRIVATE',
                    },
                    _action_meta: { copy_id: { copy: 'ORD-10' } },
                    _interactions: { secret: ['reveal'] },
                }),
                createTableRow({
                    _key: 'r2',
                    cells: {
                        order_number: 'ORD-20',
                        customer: 'Acme',
                        secret: '••••5678',
                        hidden_col: 'PRIVATE-2',
                    },
                    _interactions: { secret: ['reveal'] },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. ?open=r_offpage opens SlideOverDrawer even though r_offpage isn't in rows!
        expect(wrapper.find('[data-tabula-slide-over-drawer]').text()).toContain('OFF-99')
        await wrapper.find('[data-tabula-drawer-close]').trigger('click')

        // 2. ?highlight=r2 highlights row r2
        expect(wrapper.find('[data-tabula-row="r2"]').attributes('data-tabula-highlighted')).toBe(
            'true',
        )

        // 3. Reorderable keyboard Move Down posts operation: 'reorder' and announces live position
        expect(wrapper.find('[data-tabula-move-up="r1"]').attributes('aria-label')).toBe(
            'Move row r1 up',
        )
        expect(wrapper.find('[data-tabula-move-down="r1"]').attributes('aria-label')).toBe(
            'Move row r1 down',
        )
        await wrapper.find('[data-tabula-move-down="r1"]').trigger('click')
        await flushPromises()
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'reorder',
            ordered_keys: ['r2', 'r1'],
        })
        expect(wrapper.find('[data-tabula-reorder-status]').text()).toContain('position 2')

        // 4. ContextMenu opens on plain right-click and yields on Shift+Right-Click
        await wrapper.find('[data-tabula-row="r1"]').trigger('contextmenu', { shiftKey: true })
        expect(wrapper.find('[data-tabula-context-menu]').exists()).toBe(false)

        await wrapper.find('[data-tabula-row="r1"]').trigger('contextmenu', { clientX: 50, clientY: 60 })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-context-menu]').exists()).toBe(true)

        // Trigger tabula:clipboard action from context menu
        await wrapper.find('[data-tabula-context-item="copy_id"]').trigger('click')
        expect(writeClipboard).toHaveBeenCalledWith('ORD-10')

        // Trigger unsafe PrintRowAction -> sanitized URL blocks iframe injection
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-action="bad_print"]').trigger('click')
        expect(document.querySelectorAll('iframe')).toHaveLength(0)

        // 5. M6 Clipboard Copy (Markdown, TSV, JSON) respects visible columns & MaskedTextCell zero-leak invariant
        await wrapper.find('[data-tabula-clipboard-trigger]').trigger('click')
        await wrapper.find('[data-tabula-copy-format="markdown"]').trigger('click')
        const copiedMarkdown = String(writeClipboard.mock.calls.at(-1)?.[0] ?? '')
        expect(copiedMarkdown).toContain('••••1234')
        expect(copiedMarkdown).not.toContain('PRIVATE')

        await wrapper.find('[data-tabula-clipboard-trigger]').trigger('click')
        await wrapper.find('[data-tabula-copy-format="tsv"]').trigger('click')
        const copiedTsv = String(writeClipboard.mock.calls.at(-1)?.[0] ?? '')
        expect(copiedTsv).toContain('ORD-10\tAcme\t••••1234')
        expect(copiedTsv).not.toContain('PRIVATE')

        await wrapper.find('[data-tabula-clipboard-trigger]').trigger('click')
        await wrapper.find('[data-tabula-copy-format="json"]').trigger('click')
        const copiedJson = JSON.parse(String(writeClipboard.mock.calls.at(-1)?.[0] ?? '[]')) as Array<
            Record<string, string>
        >
        // Note step 3 moved r1 below r2, so r2 is index 0 and r1 is index 1
        expect(copiedJson[0]?.['secret']).toBe('••••5678')
        expect(copiedJson[1]?.['secret']).toBe('••••1234')
        expect(copiedJson[0]?.['hidden_col']).toBeUndefined()

        // 6. M6 Side-by-side Comparison modal via CompareRowsAction + "Highlight differences only" toggle
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="r2"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="compare"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const compareModal = wrapper.find('[data-tabula-compare-modal]')
        expect(compareModal.exists()).toBe(true)
        // Customer matches ('Acme'), Order # differs ('ORD-10' vs 'ORD-20')
        expect(compareModal.find('[data-tabula-compare-col="customer"]').exists()).toBe(true)
        expect(compareModal.find('[data-tabula-compare-col="order_number"]').exists()).toBe(true)

        await compareModal.find('[data-tabula-compare-diff-toggle]').setValue(true)
        expect(compareModal.find('[data-tabula-compare-col="customer"]').exists()).toBe(false)
        expect(compareModal.find('[data-tabula-compare-col="order_number"]').exists()).toBe(true)

        // 7. Stackable FilterPreset pills disable reordering when allow_while_filtered: false
        await wrapper.find('[data-tabula-filter-preset="overdue"]').trigger('click')
        await wrapper.find('[data-tabula-filter-preset="high_value"]').trigger('click')
        expect(transport.getCalls.at(-1)?.state.filter_presets).toEqual(['overdue', 'high_value'])
        expect(
            wrapper.find('[data-tabula-move-down="r2"]').attributes('disabled'),
        ).toBeDefined()

        // 8. FilterByRowAction populates filters cleanly
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-action="filter_same"]').trigger('click')
        expect(transport.getCalls.at(-1)?.state.filters['customer']).toBe('Acme')

        wrapper.unmount()
    })

    it('enforces isSameOriginSafeUrl guards in headless helper, useRowLocking sendBeacon/CSRF, and tabula:print-row', async () => {
        expect(isSameOriginSafeUrl(null)).toBe(false)
        expect(isSameOriginSafeUrl(undefined)).toBe(false)
        expect(isSameOriginSafeUrl('')).toBe(false)
        expect(isSameOriginSafeUrl('/unlock/lk1')).toBe(true)
        expect(isSameOriginSafeUrl('orders/42:edit')).toBe(true)
        expect(isSameOriginSafeUrl(`${window.location.origin}/unlock/lk1`)).toBe(true)
        expect(isSameOriginSafeUrl('javascript:alert(1)')).toBe(false)
        expect(isSameOriginSafeUrl('data:text/html,<script>alert(1)</script>')).toBe(false)
        expect(isSameOriginSafeUrl('//evil.test/unlock/lk1')).toBe(false)
        expect(isSameOriginSafeUrl('/\\evil.test/unlock/lk1')).toBe(false)
        expect(isSameOriginSafeUrl('\\evil.test/unlock/lk1')).toBe(false)
        expect(isSameOriginSafeUrl('https://evil.test/unlock/lk1')).toBe(false)

        vi.stubGlobal('window', undefined)
        try {
            expect(isSameOriginSafeUrl('/unlock/lk1')).toBe(true)
            expect(isSameOriginSafeUrl('orders/42:edit')).toBe(true)
            expect(isSameOriginSafeUrl('https://app.test/unlock/lk1')).toBe(false)
            expect(isSameOriginSafeUrl('//evil.test/unlock/lk1')).toBe(false)
        } finally {
            vi.unstubAllGlobals()
        }

        // Cross-origin release_url and cross-origin endpoints.set must block sendBeacon & readCsrfToken
        const sendBeaconMock = vi.fn().mockReturnValue(true)
        Object.defineProperty(window.navigator, 'sendBeacon', {
            configurable: true,
            value: sendBeaconMock,
        })
        const metaEl = document.createElement('meta')
        metaEl.setAttribute('name', 'csrf-token')
        metaEl.setAttribute('content', 'secret-token')
        document.head.appendChild(metaEl)
        const querySelectorSpy = vi.spyOn(document, 'querySelector')

        const crossOriginTransport = createMockTransport()
        crossOriginTransport.enqueueSetResponse({
            ok: true,
            locked_by: null,
            release_url: 'https://evil.test/unlock/lk1',
        })
        const crossOriginPayload = createTablePayload({
            schema: {
                lock_config: {
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
            endpoints: {
                set: 'https://evil.test/tabula/set',
            },
            rows: [createTableRow({ _key: 'lk1', cells: { id: 1 } })],
        })

        const scope1 = effectScope()
        const locking1 = scope1.run(() =>
            useRowLocking({
                schema: computed(() => crossOriginPayload.schema),
                endpoints: computed(() => crossOriginPayload.endpoints),
                rows: computed(() => crossOriginPayload.data),
                transport: crossOriginTransport,
            }),
        )!
        await locking1.acquireRowLock('lk1')
        await locking1.releaseRowLock('lk1', true)
        expect(sendBeaconMock).not.toHaveBeenCalled()
        expect(querySelectorSpy).not.toHaveBeenCalled()
        scope1.stop()

        // Protocol-relative release_url must not be used; same-origin endpoints.set fallback is allowed
        const fallbackTransport = createMockTransport()
        fallbackTransport.enqueueSetResponse({
            ok: true,
            locked_by: null,
            release_url: '//evil.test/unlock/lk2',
        })
        const sameOriginPayload = createTablePayload({
            schema: {
                lock_config: {
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
            endpoints: {
                set: '/tabula/orders/set',
            },
            rows: [createTableRow({ _key: 'lk2', cells: { id: 2 } })],
        })
        const scope2 = effectScope()
        const locking2 = scope2.run(() =>
            useRowLocking({
                schema: computed(() => sameOriginPayload.schema),
                endpoints: computed(() => sameOriginPayload.endpoints),
                rows: computed(() => sameOriginPayload.data),
                transport: fallbackTransport,
            }),
        )!
        await locking2.acquireRowLock('lk2')
        await locking2.releaseRowLock('lk2', true)
        expect(sendBeaconMock).toHaveBeenCalledTimes(1)
        expect(sendBeaconMock.mock.calls[0]?.[0]).toBe('/tabula/orders/set')
        expect(sendBeaconMock.mock.calls[0]?.[1]).toBeInstanceOf(FormData)
        scope2.stop()
        metaEl.remove()

        // tabula:print-row rejects cross-origin & protocol-relative URLs and allows same-origin URLs
        const printSpy = vi.fn()
        Object.defineProperty(window, 'print', {
            configurable: true,
            value: printSpy,
        })

        const makePrintAction = (key: string, url: string): ActionSchema => ({
            key,
            label: key,
            icon: null,
            type: 'frontend',
            variant: 'secondary',
            confirm: null,
            fields: [],
            route: null,
            frontend: { event: 'tabula:print-row', data: { url } },
            modal: null,
        })

        const printPayload = createTablePayload({
            schema: {
                name: 'print_orders',
                row_actions: [
                    makePrintAction('print_cross', 'https://evil.test/print/r1'),
                    makePrintAction('print_proto', '//evil.test/print/r1'),
                    makePrintAction('print_backslash', '/\\evil.test/print/r1'),
                    makePrintAction('print_same', '/orders/r1/print'),
                ],
            },
            columns: [createColumnSchema({ key: 'num', label: 'Order #' })],
            rows: [createTableRow({ _key: 'r1', cells: { num: 'ORD-1' } })],
        })

        const printWrapper = mount(DataTable, {
            props: {
                initial: printPayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
            attachTo: document.body,
        })

        await printWrapper.find('[data-tabula-row="r1"] [data-tabula-action="print_cross"]').trigger('click')
        await printWrapper.find('[data-tabula-row="r1"] [data-tabula-action="print_proto"]').trigger('click')
        await printWrapper.find('[data-tabula-row="r1"] [data-tabula-action="print_backslash"]').trigger('click')
        expect(document.querySelectorAll('iframe')).toHaveLength(0)
        expect(printSpy).not.toHaveBeenCalled()

        await printWrapper.find('[data-tabula-row="r1"] [data-tabula-action="print_same"]').trigger('click')
        const frames = document.querySelectorAll('iframe[data-tabula-print-frame="true"]')
        expect(frames).toHaveLength(1)
        expect(frames[0]?.getAttribute('src')).toBe('/orders/r1/print')

        printWrapper.unmount()
    })
})

import { type DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGrid from '../../resources/js/components/TableGrid.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    UseGridRangeSelectionReturn,
    UseSpreadsheetEditingReturn,
} from '../../resources/js/types/components'
import type { ColumnSchema } from '../../resources/js/types/schema'
import type { TableInitialPayload, TableRow } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

interface GridExpose {
    scrollContainerEl: HTMLDivElement | null
    rangeSelection: UseGridRangeSelectionReturn
    spreadsheetEditing: UseSpreadsheetEditingReturn
}

interface MountedWrapper {
    unmount: () => void
}

const mountedWrappers: MountedWrapper[] = []

function trackWrapper<T extends MountedWrapper>(wrapper: T): T {
    mountedWrappers.push(wrapper)
    return wrapper
}

async function settle(): Promise<void> {
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    await vi.dynamicImportSettled()
    await flushPromises()
}

function makeSpreadsheetColumns(): ColumnSchema[] {
    return [
        createColumnSchema({
            key: 'title',
            label: 'Title',
            sortable: false,
            component: {
                name: 'tabula:editable-text',
                props: {},
                interactions: [{ name: 'update' }],
            },
        }),
        createColumnSchema({
            key: 'qty',
            label: 'Qty',
            sortable: false,
            component: {
                name: 'tabula:editable-number',
                props: {},
                interactions: [{ name: 'update' }],
            },
        }),
        createColumnSchema({
            key: 'due_date',
            label: 'Due Date',
            sortable: false,
            component: {
                name: 'tabula:editable-date',
                props: {},
                interactions: [{ name: 'update' }],
            },
        }),
        createColumnSchema({
            key: 'ssn',
            label: 'SSN',
            sortable: false,
            component: {
                name: 'tabula:masked-text',
                props: { masked_value: '•••-••-9999' },
                interactions: [{ name: 'break_glass_reveal' }],
            },
        }),
    ]
}

function makeSpreadsheetRows(): TableRow[] {
    return [
        createTableRow({
            _key: 'r1',
            _version: 'v1',
            _interactions: { title: ['update'], qty: ['update'], due_date: ['update'] },
            cells: { title: 'Alpha', qty: 100, due_date: '2026-01-01', ssn: '•••-••-1111' },
        }),
        createTableRow({
            _key: 'r2',
            _version: 'v1',
            _interactions: { title: ['update'], qty: ['update'], due_date: ['update'] },
            cells: { title: 'Beta', qty: 200, due_date: '2026-01-03', ssn: '•••-••-2222' },
        }),
        createTableRow({
            _key: 'r3',
            _version: 'v1',
            _interactions: { title: ['update'], qty: ['update'], due_date: ['update'] },
            cells: { title: 'Gamma', qty: 300, due_date: '2026-01-05', ssn: '•••-••-3333' },
        }),
        createTableRow({
            _key: 'r4',
            _version: 'v1',
            _interactions: { title: ['update'], qty: ['update'], due_date: ['update'] },
            cells: { title: 'Delta', qty: 400, due_date: '2026-01-07', ssn: '•••-••-4444' },
        }),
    ]
}

function getTableFromGrid<T>(wrapper: Pick<VueWrapper, 'findComponent'>): T {
    const props = wrapper.findComponent(TableGrid).props() as Record<string, unknown>
    return props['table'] as T
}

function makePayload(overrides?: {
    columns?: ColumnSchema[]
    rows?: TableRow[]
    maxChangesPerBatch?: number
    dir?: 'ltr' | 'rtl'
    keyboardNavigation?: boolean
    reorderable?: boolean
    columnOrdering?: boolean
    lockConfig?: { ttl_seconds: number; heartbeat_seconds: number; block_other_editors: boolean } | null
}): TableInitialPayload {
    const payload = createTablePayload({
        schema: {
            name: 'spreadsheet_orders',
            dir: overrides?.dir ?? 'ltr',
            capabilities: {
                component_interactions: true,
                batch_cell_editing: true,
                range_selection: true,
                fill_handle: true,
                multi_cell_paste: true,
                find_replace: true,
                find_replace_edit: true,
                keyboard_navigation: overrides?.keyboardNavigation ?? false,
                column_resizing: true,
                column_ordering: overrides?.columnOrdering ?? false,
                reorderable: overrides?.reorderable ?? false,
            },
            ...(overrides?.lockConfig !== undefined ? { lock_config: overrides.lockConfig } : {}),
        },
        columns: overrides?.columns ?? makeSpreadsheetColumns(),
        rows: overrides?.rows ?? makeSpreadsheetRows(),
    })
    // createTablePayload() currently omits batch_editing forwarding; attach it directly.
    payload.schema.batch_editing = {
        max_changes_per_batch: overrides?.maxChangesPerBatch ?? 200,
        transactional: true,
    }
    return payload
}

function getCell(
    wrapper: Pick<VueWrapper, 'find'>,
    rowKey: string,
    colKey: string,
): DOMWrapper<Element> {
    const cell = wrapper.find(`tr[data-tabula-row="${rowKey}"] td[data-tabula-cell="${colKey}"]`)
    if (!cell.exists()) {
        throw new Error(`Cell ${rowKey}:${colKey} not found.`)
    }
    return cell
}

function getGridExpose(wrapper: Pick<VueWrapper, 'findComponent'>): GridExpose {
    const gridComp = wrapper.findComponent(TableGrid)
    if (!gridComp.exists()) {
        throw new Error('TableGrid component not mounted.')
    }
    return gridComp.vm as unknown as GridExpose
}

function dispatchPointer(
    target: Element | Window,
    type: string,
    init: PointerEventInit = {},
): void {
    const event = new PointerEvent(type, {
        bubbles: true,
        cancelable: true,
        button: 0,
        ...init,
    })
    target.dispatchEvent(event)
}

function createClipboardEvent(type: 'copy' | 'paste', initialText = ''): {
    event: Event
    getWrittenText: () => string | null
} {
    let written: string | null = null
    const clipboardData = {
        getData: (format: string) => (format === 'text/plain' ? initialText : ''),
        setData: (format: string, value: string) => {
            if (format === 'text/plain') {
                written = value
            }
        },
    }
    const event = new Event(type, { bubbles: true, cancelable: true })
    Object.defineProperty(event, 'clipboardData', {
        value: clipboardData,
        configurable: true,
    })
    return { event, getWrittenText: () => written }
}

function mountGrid(payload: TableInitialPayload, transport = createMockTransport()) {
    return trackWrapper(
        mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        }),
    )
}

describe('spreadsheetRangeAndFill (mounted TableGrid)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        vi.restoreAllMocks()
    })

    it('supports Click and Shift+Click rectangular selection with data-tabula-cell-selected and data-tabula-cell-active', async () => {
        const wrapper = mountGrid(makePayload({ keyboardNavigation: false }))
        await settle()

        // Plain click selects anchor cell r1:title
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-active')).toBe('true')
        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-selected')).toBeUndefined()

        // Shift+Click extends range across 2x2 rectangle (r1..r2, title..qty)
        dispatchPointer(getCell(wrapper, 'r2', 'qty').element, 'pointerdown', { shiftKey: true })
        dispatchPointer(window, 'pointerup')
        await nextTick()

        for (const rk of ['r1', 'r2']) {
            for (const ck of ['title', 'qty']) {
                expect(getCell(wrapper, rk, ck).attributes('data-tabula-cell-selected')).toBe('true')
            }
        }
        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-active')).toBe('true')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-active')).toBeUndefined()
        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-cell-selected')).toBeUndefined()
        expect(getCell(wrapper, 'r1', 'due_date').attributes('data-tabula-cell-selected')).toBeUndefined()

        // Fill handle sits on the bottom-right corner of the active range only
        expect(getCell(wrapper, 'r2', 'qty').find('[data-tabula-fill-handle]').exists()).toBe(true)
        expect(getCell(wrapper, 'r1', 'title').find('[data-tabula-fill-handle]').exists()).toBe(false)

        // Plain click resets range back to single cell
        dispatchPointer(getCell(wrapper, 'r3', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-cell-active')).toBe('true')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBeUndefined()
    })

    it('supports Shift+Arrow range extension (including RTL and Escape clear) when keyboard_navigation is false', async () => {
        const wrapper = mountGrid(makePayload({ keyboardNavigation: false, dir: 'ltr' }))
        await settle()

        const section = wrapper.find('section[data-tabula-table]')
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        await section.trigger('keydown', { key: 'ArrowDown', shiftKey: true })
        await section.trigger('keydown', { key: 'ArrowRight', shiftKey: true })
        await nextTick()

        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r1', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r2', 'title').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-active')).toBe('true')

        // Shrink back with Shift+ArrowUp
        await section.trigger('keydown', { key: 'ArrowUp', shiftKey: true })
        await nextTick()
        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-selected')).toBeUndefined()
        expect(getCell(wrapper, 'r1', 'qty').attributes('data-tabula-cell-active')).toBe('true')

        // Escape clears the active range
        await section.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBeUndefined()
        expect(wrapper.find('[data-tabula-fill-handle]').exists()).toBe(false)

        // Verify RTL horizontal inversion (Shift+ArrowLeft extends forward to next column)
        const rtlWrapper = mountGrid(makePayload({ keyboardNavigation: false, dir: 'rtl' }))
        await settle()
        const rtlSection = rtlWrapper.find('section[data-tabula-table]')
        dispatchPointer(getCell(rtlWrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        await rtlSection.trigger('keydown', { key: 'ArrowLeft', shiftKey: true })
        await nextTick()
        expect(getCell(rtlWrapper, 'r1', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(rtlWrapper, 'r1', 'qty').attributes('data-tabula-cell-active')).toBe('true')
    })

    it('supports pointer drag selection and ignores interactive controls, resize handles, and reorder grips', async () => {
        const wrapper = mountGrid(makePayload({ reorderable: true, columnOrdering: true }))
        await settle()

        // Drag from r1:title to r3:qty
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(getCell(wrapper, 'r3', 'qty').element, 'pointerenter')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r3', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r3', 'qty').attributes('data-tabula-cell-active')).toBe('true')
        expect(getCell(wrapper, 'r4', 'title').attributes('data-tabula-cell-selected')).toBeUndefined()

        // Clicking an interactive button inside a cell must NOT start/replace selection
        const triggerBtn = getCell(wrapper, 'r4', 'title').find('button')
        expect(triggerBtn.exists()).toBe(true)
        dispatchPointer(triggerBtn.element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        expect(getCell(wrapper, 'r4', 'title').attributes('data-tabula-cell-selected')).toBeUndefined()
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')

        // Clicking a resize handle, row drag handle, or column drag handle must NOT change selection
        const resizeHandle = wrapper.find('[data-tabula-resize-handle]')
        expect(resizeHandle.exists()).toBe(true)
        dispatchPointer(resizeHandle.element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')

        const dragHandle = wrapper.find('[data-tabula-drag-handle]')
        expect(dragHandle.exists()).toBe(true)
        dispatchPointer(dragHandle.element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')

        const columnDragHandle = wrapper.find('[data-tabula-column-drag-handle]')
        expect(columnDragHandle.exists()).toBe(true)
        dispatchPointer(columnDragHandle.element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-cell-selected')).toBe('true')
    })

    it('stages linear numeric, repeat text, and linear date fill-handle drags strictly into dirtyCells leaving row.cells untouched', async () => {
        const rows = makeSpreadsheetRows()
        // Set non-linear initial values on r3/r4 so linear extrapolation changes them unmistakably
        rows[2]!.cells['qty'] = 999
        rows[3]!.cells['qty'] = 888
        rows[2]!.cells['due_date'] = '2026-06-01'

        const transport = createMockTransport()
        const wrapper = mountGrid(makePayload({ rows }), transport)
        await settle()

        const grid = getGridExpose(wrapper)

        // 1) Two-seed linear numeric fill: r1:qty (100) + r2:qty (200) -> drag down to r4:qty (300, 400)
        dispatchPointer(getCell(wrapper, 'r1', 'qty').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        dispatchPointer(getCell(wrapper, 'r2', 'qty').element, 'pointerdown', { shiftKey: true })
        dispatchPointer(window, 'pointerup')
        await nextTick()

        const fillHandle = getCell(wrapper, 'r2', 'qty').find('[data-tabula-fill-handle]')
        expect(fillHandle.exists()).toBe(true)

        dispatchPointer(fillHandle.element, 'pointerdown')
        dispatchPointer(getCell(wrapper, 'r4', 'qty').element, 'pointerenter')
        await nextTick()

        expect(getCell(wrapper, 'r3', 'qty').attributes('data-tabula-fill-preview')).toBe('true')
        expect(getCell(wrapper, 'r4', 'qty').attributes('data-tabula-fill-preview')).toBe('true')

        dispatchPointer(window, 'pointerup')
        await settle()

        expect(getCell(wrapper, 'r3', 'qty').attributes('data-tabula-fill-preview')).toBeUndefined()
        expect(getCell(wrapper, 'r4', 'qty').attributes('data-tabula-fill-preview')).toBeUndefined()

        // Verify staged strictly into dirtyCells and source row.cells untouched
        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
            rows: { value: readonly TableRow[] }
        }>(wrapper)
        expect(tableVm.dirtyCells.value.get('r3:qty')?.value).toBe(300)
        expect(tableVm.dirtyCells.value.get('r4:qty')?.value).toBe(400)
        expect(tableVm.rows.value.find((r) => r._key === 'r3')?.cells['qty']).toBe(999)
        expect(tableVm.rows.value.find((r) => r._key === 'r4')?.cells['qty']).toBe(888)
        expect(rows[2]!.cells['qty']).toBe(999)
        expect(rows[3]!.cells['qty']).toBe(888)
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('2')

        // 2) Single-seed repeat fill: r1:title ('Alpha') -> drag down to r2:title
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        dispatchPointer(getCell(wrapper, 'r1', 'title').find('[data-tabula-fill-handle]').element, 'pointerdown')
        dispatchPointer(getCell(wrapper, 'r2', 'title').element, 'pointerenter')
        dispatchPointer(window, 'pointerup')
        await settle()

        expect(tableVm.dirtyCells.value.get('r2:title')?.value).toBe('Alpha')
        expect(tableVm.rows.value.find((r) => r._key === 'r2')?.cells['title']).toBe('Beta')

        // 3) Two-seed linear date fill: r1:due_date (2026-01-01) + r2:due_date (2026-01-03) -> r3:due_date (2026-01-05)
        dispatchPointer(getCell(wrapper, 'r1', 'due_date').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        dispatchPointer(getCell(wrapper, 'r2', 'due_date').element, 'pointerdown', { shiftKey: true })
        dispatchPointer(window, 'pointerup')
        await nextTick()
        dispatchPointer(getCell(wrapper, 'r2', 'due_date').find('[data-tabula-fill-handle]').element, 'pointerdown')
        dispatchPointer(getCell(wrapper, 'r3', 'due_date').element, 'pointerenter')
        dispatchPointer(window, 'pointerup')
        await settle()

        expect(tableVm.dirtyCells.value.get('r3:due_date')?.value).toBe('2026-01-05')
        expect(tableVm.rows.value.find((r) => r._key === 'r3')?.cells['due_date']).toBe('2026-06-01')
        expect(grid.spreadsheetEditing.canUndoSpreadsheet.value).toBe(true)
    })

    it('skips locked, masked, and unauthorized cells during paste/fill and announces counts in aria-live status', async () => {
        const cols = [
            createColumnSchema({
                key: 'title',
                label: 'Title',
                component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
            }),
            createColumnSchema({
                key: 'ssn',
                label: 'SSN',
                component: {
                    name: 'tabula:masked-text',
                    props: { masked_value: '•••-••-9999' },
                    interactions: [{ name: 'break_glass_reveal' }],
                },
            }),
        ]
        const rows: TableRow[] = [
            createTableRow({
                _key: 'r1',
                _version: 'v1',
                _interactions: { title: ['update'] },
                cells: { title: 'Editable', ssn: '•••-••-1111' },
            }),
            createTableRow({
                _key: 'r2',
                _version: 'v1',
                _interactions: { title: ['update'] },
                _locked_by: {
                    user_id: 'user-9',
                    name: 'Bob',
                    expires_at: '2026-12-23T18:05:00Z',
                },
                cells: { title: 'Locked Row', ssn: '•••-••-2222' },
            }),
            createTableRow({
                _key: 'r3',
                _version: 'v1',
                _interactions: {},
                cells: { title: 'No Auth', ssn: '•••-••-3333' },
            }),
        ]
        const wrapper = mountGrid(
            makePayload({
                columns: cols,
                rows,
                lockConfig: { ttl_seconds: 60, heartbeat_seconds: 20, block_other_editors: true },
            }),
        )
        await settle()

        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        const grid = getGridExpose(wrapper)
        const { event: pasteEvent } = createClipboardEvent(
            'paste',
            'New Title\t999-99-9999\nBlocked Lock\t888-88-8888\nBlocked Auth\t777-77-7777\n',
        )
        grid.scrollContainerEl!.dispatchEvent(pasteEvent)
        await settle()

        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
            rows: { value: readonly TableRow[] }
        }>(wrapper)
        expect(tableVm.dirtyCells.value.size).toBe(1)
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('New Title')
        expect(tableVm.dirtyCells.value.has('r2:title')).toBe(false)
        expect(tableVm.dirtyCells.value.has('r3:title')).toBe(false)
        expect(tableVm.dirtyCells.value.has('r1:ssn')).toBe(false)
        // Original row.cells untouched
        expect(rows[0]!.cells['title']).toBe('Editable')
        expect(rows[1]!.cells['title']).toBe('Locked Row')
        expect(rows[2]!.cells['title']).toBe('No Auth')

        const liveRegion = wrapper.find('[data-tabula-spreadsheet-status][aria-live="polite"]')
        expect(liveRegion.exists()).toBe(true)
        const statusText = liveRegion.text()
        expect(statusText).toContain('1')
        expect(statusText).toContain('5 skipped')
        expect(statusText).toContain('1 locked')
        expect(statusText).toContain('3 masked')
        expect(statusText).toContain('1 unauthorized')
    })

    it('refuses fill/paste exceeding max_changes_per_batch before staging any cell', async () => {
        const wrapper = mountGrid(makePayload({ maxChangesPerBatch: 2 }))
        await settle()

        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        const grid = getGridExpose(wrapper)
        const { event: pasteEvent } = createClipboardEvent(
            'paste',
            'One\nTwo\nThree\n',
        )
        grid.scrollContainerEl!.dispatchEvent(pasteEvent)
        await settle()

        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
            isBatchEditMode: { value: boolean }
        }>(wrapper)
        expect(tableVm.dirtyCells.value.size).toBe(0)
        expect(tableVm.isBatchEditMode.value).toBe(false)

        const liveText = wrapper.find('[data-tabula-spreadsheet-status]').text()
        expect(liveText).toContain('3')
        expect(liveText).toContain('2')
    })

    it('shows large-paste confirmation banner above 25 cells, cancels cleanly, confirms staging, and refuses batch cap first', async () => {
        const cols = [
            createColumnSchema({
                key: 'title',
                label: 'Title',
                component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
            }),
            createColumnSchema({
                key: 'note',
                label: 'Note',
                component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
            }),
        ]
        const rows = Array.from({ length: 14 }, (_, idx) =>
            createTableRow({
                _key: `r${idx + 1}`,
                _version: 'v1',
                _interactions: { title: ['update'], note: ['update'] },
                cells: { title: `Row ${idx + 1}`, note: `Note ${idx + 1}` },
            }),
        )
        const tsv = Array.from({ length: 14 }, (_, idx) => `T${idx + 1}\tN${idx + 1}`).join('\n')

        const wrapper = mountGrid(makePayload({ columns: cols, rows, maxChangesPerBatch: 200 }))
        await settle()

        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()

        const grid = getGridExpose(wrapper)
        grid.scrollContainerEl!.dispatchEvent(createClipboardEvent('paste', tsv).event)
        await nextTick()

        const banner = wrapper.find('[data-tabula-large-paste-confirm]')
        expect(banner.exists()).toBe(true)
        expect(banner.attributes('role')).toBe('alertdialog')
        expect(banner.attributes('aria-live')).toBeUndefined()
        const describedById = banner.attributes('aria-describedby')
        expect(describedById).toBeTruthy()
        const messageEl = wrapper.find(`[id="${describedById}"]`)
        expect(messageEl.exists()).toBe(true)
        expect(messageEl.text()).toContain('28')
        expect(messageEl.text()).toContain('14')

        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
        }>(wrapper)
        expect(tableVm.dirtyCells.value.size).toBe(0)

        // Cancel leaves dirtyCells empty
        await wrapper.find('[data-tabula-large-paste-cancel]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-large-paste-confirm]').exists()).toBe(false)
        expect(tableVm.dirtyCells.value.size).toBe(0)

        // Re-paste and confirm stages all 28 cells without mutating row.cells
        grid.scrollContainerEl!.dispatchEvent(createClipboardEvent('paste', tsv).event)
        await nextTick()
        await wrapper.find('[data-tabula-large-paste-submit]').trigger('click')
        await settle()

        expect(wrapper.find('[data-tabula-large-paste-confirm]').exists()).toBe(false)
        expect(tableVm.dirtyCells.value.size).toBe(28)
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('T1')
        expect(tableVm.dirtyCells.value.get('r14:note')?.value).toBe('N14')
        expect(rows[0]!.cells['title']).toBe('Row 1')

        // When paste exceeds max_changes_per_batch, refuses directly without confirm banner
        const cappedWrapper = mountGrid(makePayload({ columns: cols, rows, maxChangesPerBatch: 20 }))
        await settle()
        dispatchPointer(getCell(cappedWrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        getGridExpose(cappedWrapper).scrollContainerEl!.dispatchEvent(
            createClipboardEvent('paste', tsv).event,
        )
        await nextTick()
        expect(cappedWrapper.find('[data-tabula-large-paste-confirm]').exists()).toBe(false)
        expect(cappedWrapper.find('[data-tabula-spreadsheet-status]').text()).toContain('21')
        expect(cappedWrapper.find('[data-tabula-spreadsheet-status]').text()).toContain('20')
    })

    it('never leaks masked-text secrets on TSV range copy even with tampered dirtyCells entries', async () => {
        const cols = [
            createColumnSchema({
                key: 'title',
                label: 'Title',
                component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
            }),
            createColumnSchema({
                key: 'ssn',
                label: 'SSN',
                component: {
                    name: 'tabula:masked-text',
                    props: { masked_value: '•••-••-XXXX' },
                    interactions: [{ name: 'break_glass_reveal' }],
                },
            }),
        ]
        const rows: TableRow[] = [
            createTableRow({
                _key: 'r1',
                _version: 'v1',
                _interactions: { title: ['update'] },
                cells: { title: 'Alice', ssn: '•••-••-XXXX' },
            }),
        ]
        const wrapper = mountGrid(makePayload({ columns: cols, rows }))
        await settle()

        const tableVm = getTableFromGrid<{
            stageCellChange: (
                rowKey: string,
                columnKey: string,
                value: unknown,
                options?: { interaction?: string; payload?: Record<string, unknown> },
            ) => void
        }>(wrapper)
        // Simulate a tampered client dirtyCells entry trying to inject an unmasked SSN secret.
        tableVm.stageCellChange('r1', 'ssn', '123-45-6789', {
            interaction: 'update',
            payload: { value: '123-45-6789' },
        })
        await nextTick()

        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        dispatchPointer(getCell(wrapper, 'r1', 'ssn').element, 'pointerdown', { shiftKey: true })
        dispatchPointer(window, 'pointerup')
        await nextTick()

        const grid = getGridExpose(wrapper)
        const { event: copyEvent, getWrittenText } = createClipboardEvent('copy')
        grid.scrollContainerEl!.dispatchEvent(copyEvent)

        expect(copyEvent.defaultPrevented).toBe(true)
        const written = getWrittenText()
        expect(written).toBe('Alice\t•••-••-XXXX')
        expect(written).not.toContain('123-45-6789')
    })

    it('supports single-step undo via Ctrl+Z reverting only the last spreadsheet operation', async () => {
        const wrapper = mountGrid(makePayload())
        await settle()

        const section = wrapper.find('section[data-tabula-table]')
        const grid = getGridExpose(wrapper)
        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
        }>(wrapper)

        // First paste: r1:title = 'First'
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        await nextTick()
        grid.scrollContainerEl!.dispatchEvent(createClipboardEvent('paste', 'First').event)
        await settle()
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('First')

        // Second paste: r1:title = 'Second', r2:title = 'Two'
        grid.scrollContainerEl!.dispatchEvent(createClipboardEvent('paste', 'Second\nTwo').event)
        await settle()
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('Second')
        expect(tableVm.dirtyCells.value.get('r2:title')?.value).toBe('Two')

        // Single Ctrl+Z reverts second op back to previous dirty state ('First') and removes r2:title
        await section.trigger('keydown', { key: 'z', ctrlKey: true })
        await settle()
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('First')
        expect(tableVm.dirtyCells.value.has('r2:title')).toBe(false)
        expect(grid.spreadsheetEditing.canUndoSpreadsheet.value).toBe(false)

        // Second Ctrl+Z is a no-op (single-step undo)
        await section.trigger('keydown', { key: 'z', ctrlKey: true })
        await settle()
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('First')
    })

    it('keyboard Shift+ArrowDown from focused non-origin cell without prior pointerdown extends selection and announces range', async () => {
        const wrapper = mountGrid(makePayload({ keyboardNavigation: false }))
        await settle()

        const focusTarget = getCell(wrapper, 'r2', 'qty').find('button')
        expect(focusTarget.exists()).toBe(true)

        ;(focusTarget.element as HTMLButtonElement).focus()
        expect(document.activeElement).toBe(focusTarget.element)

        await focusTarget.trigger('keydown', { key: 'ArrowDown', shiftKey: true })
        await nextTick()

        expect(getCell(wrapper, 'r2', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r3', 'qty').attributes('data-tabula-cell-selected')).toBe('true')
        expect(getCell(wrapper, 'r1', 'qty').attributes('data-tabula-cell-selected')).toBeUndefined()
        expect(wrapper.find('[data-tabula-spreadsheet-status]').text()).toContain(
            'Selected 2 rows by 1 column',
        )
    })
})

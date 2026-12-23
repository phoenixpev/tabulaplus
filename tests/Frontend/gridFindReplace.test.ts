import { type DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, nextTick, shallowRef } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGrid from '../../resources/js/components/TableGrid.vue'
import { useGridFindReplace } from '../../resources/js/composables/useGridFindReplace'
import { useGridRangeSelection } from '../../resources/js/composables/useGridRangeSelection'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    KeydownDelegateOptions,
    ServerTableRuntimeBridge,
} from '../../resources/js/transports/types'
import type {
    UseGridFindReplaceReturn,
    UseGridRangeSelectionReturn,
} from '../../resources/js/types/components'
import type { ColumnSchema, TreeGridViewProps } from '../../resources/js/types/schema'
import type { TableInitialPayload, TableRow, TreeRowMeta } from '../../resources/js/types/wire'

const bridgeRegistrations = vi.hoisted(() => ({
    delegates: [] as Array<{ options: KeydownDelegateOptions | undefined }>,
    reset() {
        this.delegates.length = 0
    },
}))

vi.mock('../../resources/js/transports/types', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../resources/js/transports/types')>()
    return {
        ...actual,
        registerServerTableRuntimeBridge(
            controller: object,
            bridge: ServerTableRuntimeBridge,
        ) {
            const wrappedBridge: ServerTableRuntimeBridge = {
                ...bridge,
                registerKeydownDelegate(delegate, delegateOptions) {
                    bridgeRegistrations.delegates.push({ options: delegateOptions })
                    return bridge.registerKeydownDelegate(delegate, delegateOptions)
                },
            }
            actual.registerServerTableRuntimeBridge(controller, wrappedBridge)
        },
    }
})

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

interface GridExpose {
    scrollContainerEl: HTMLDivElement | null
    rangeSelection: UseGridRangeSelectionReturn
    findReplace: UseGridFindReplaceReturn & { flushSearch?: () => void }
}

interface MountedWrapper {
    unmount: () => void
}

const mountedWrappers: MountedWrapper[] = []

function trackWrapper<T extends MountedWrapper>(wrapper: T): T {
    mountedWrappers.push(wrapper)
    return wrapper
}

async function flushFindSearch(wrapper: Pick<VueWrapper, 'findComponent'>): Promise<void> {
    const grid = wrapper.findComponent(TableGrid).vm as unknown as GridExpose
    expect(typeof grid.findReplace.flushSearch).toBe('function')
    grid.findReplace.flushSearch!()
    await nextTick()
}

async function settle(): Promise<void> {
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    await vi.dynamicImportSettled()
    await flushPromises()
}

function makeColumns(): ColumnSchema[] {
    return [
        createColumnSchema({
            key: 'title',
            label: 'Title',
            sortable: false,
            component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
        }),
        createColumnSchema({
            key: 'notes',
            label: 'Notes',
            sortable: false,
            component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
        }),
        createColumnSchema({
            key: 'secret',
            label: 'Secret',
            sortable: false,
            component: {
                name: 'tabula:masked-text',
                props: { masked_value: '•••-MASKED' },
                interactions: [{ name: 'break_glass_reveal' }],
            },
        }),
    ]
}

function makeRows(): TableRow[] {
    return [
        createTableRow({
            _key: 'r1',
            _version: 'v1',
            _interactions: { title: ['update'], notes: ['update'] },
            cells: { title: 'Alpha-1', notes: 'alpha task', secret: 'Alpha-SECRET' },
        }),
        createTableRow({
            _key: 'r2',
            _version: 'v1',
            _interactions: { title: ['update'], notes: ['update'] },
            cells: { title: 'Beta-2', notes: 'Alpha note', secret: '•••-MASKED' },
        }),
        createTableRow({
            _key: 'r3',
            _version: 'v1',
            _interactions: { title: ['update'], notes: ['update'] },
            cells: { title: 'Alpha-3', notes: 'gamma alpha', secret: '•••-MASKED' },
        }),
    ]
}

function getTableFromGrid<T>(wrapper: Pick<VueWrapper, 'findComponent'>): T {
    const props = wrapper.findComponent(TableGrid).props() as Record<string, unknown>
    return props['table'] as T
}

function makePayload(overrides?: {
    keyboardNavigation?: boolean
    findReplaceEdit?: boolean
    commandPalette?: boolean
    maxChangesPerBatch?: number
    columns?: ColumnSchema[]
    rows?: TableRow[]
    lockConfig?: { ttl_seconds: number; heartbeat_seconds: number; block_other_editors: boolean }
    treeView?: boolean
}): TableInitialPayload {
    const treeProps: TreeGridViewProps = {
        strategy: 'lazy',
        storage: 'adjacency_list',
        hierarchy_column: 'title',
        max_depth: 5,
        default_expanded_depth: 0,
        children_per_page: 10,
        indent_px: 24,
        show_connectors: true,
        show_child_counts: true,
        include_ancestors_on_match: true,
        selection_mode: 'independent',
        can_reparent: false,
        allow_root_drop: true,
        has_order_column: false,
        rollups: {},
    }

    const baseRows = overrides?.rows ?? makeRows()
    const rows = overrides?.treeView
        ? baseRows.map((row): TableRow => {
              const treeMeta: TreeRowMeta = {
                  parent_key: null,
                  depth: 0,
                  has_children: false,
                  children_count: 0,
                  is_leaf: true,
                  expanded: false,
                  matched: false,
                  is_ancestor_context: false,
                  depth_capped: false,
                  can_reparent: false,
                  can_accept_children: false,
              }
              return { ...row, _tree: treeMeta }
          })
        : baseRows

    const payload = createTablePayload({
        schema: {
            name: 'find_orders',
            command_palette: overrides?.commandPalette ?? true,
            capabilities: {
                component_interactions: true,
                batch_cell_editing: true,
                range_selection: true,
                fill_handle: true,
                multi_cell_paste: true,
                find_replace: true,
                find_replace_edit: overrides?.findReplaceEdit ?? true,
                keyboard_navigation: overrides?.keyboardNavigation ?? false,
            },
            ...(overrides?.lockConfig ? { lock_config: overrides.lockConfig } : {}),
            ...(overrides?.treeView
                ? {
                      view_modes: [
                          {
                              key: 'table',
                              label: 'Table',
                              icon: null,
                              component: 'tabula:view-table',
                              default: false,
                              props: {},
                          },
                          {
                              key: 'tree',
                              label: 'Tree',
                              icon: null,
                              component: 'tabula:view-tree',
                              default: true,
                              props: { ...treeProps },
                          },
                      ],
                  }
                : {}),
        },
        columns: overrides?.columns ?? makeColumns(),
        rows,
        ...(overrides?.treeView ? { state: { mode: 'tree' } } : {}),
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

function dispatchPointer(
    target: Element | Window,
    type: string,
    init: PointerEventInit = {},
): void {
    target.dispatchEvent(
        new PointerEvent(type, { bubbles: true, cancelable: true, button: 0, ...init }),
    )
}

function mountTable(payload: TableInitialPayload, transport = createMockTransport()) {
    return trackWrapper(
        mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        }),
    )
}

describe('gridFindReplace (mounted DataTable & keydown priority)', () => {
    beforeEach(() => {
        bridgeRegistrations.reset()
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        vi.restoreAllMocks()
    })

    it('opens TableFindReplaceBar on Ctrl+F and Ctrl+H even when keyboard_navigation is false, with a single shared instance', async () => {
        const wrapper = mountTable(makePayload({ keyboardNavigation: false, findReplaceEdit: true }))
        await settle()

        // Zero duplicate find/replace shortcut handlers (priority: 100 registered exactly ONCE!)
        const priority100Delegates = bridgeRegistrations.delegates.filter(
            (entry) => entry.options?.priority === 100,
        )
        expect(priority100Delegates).toHaveLength(1)
        expect(priority100Delegates[0]?.options?.allowWithoutKeyboardNav).toBe(true)

        const section = wrapper.find('section[data-tabula-table]')
        const grid = wrapper.findComponent(TableGrid).vm as unknown as GridExpose

        // Ctrl+F opens in find mode (replace input hidden)
        await section.trigger('keydown', { key: 'f', ctrlKey: true })
        await settle()

        expect(grid.findReplace.isOpen.value).toBe(true)
        expect(grid.findReplace.mode.value).toBe('find')
        expect(wrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-find-input]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-replace-input]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-find-scope-label]').text()).toContain('3')

        // Typing into DataTableContent's bar updates the exact same findReplace state exposed by TableGrid
        await wrapper.find('[data-tabula-find-input]').setValue('Beta-2')
        await flushFindSearch(wrapper)
        expect(grid.findReplace.query.value).toBe('Beta-2')
        expect(getCell(wrapper, 'r2', 'title').attributes('data-tabula-find-active')).toBe('true')

        // Escape closes the bar
        await wrapper.find('[data-tabula-find-replace-bar]').trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(wrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(false)

        // Ctrl+H opens in replace mode (replace input visible)
        await section.trigger('keydown', { key: 'h', ctrlKey: true })
        await settle()
        expect(wrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-replace-input]').exists()).toBe(true)

        // When find_replace_edit is false, Ctrl+H falls back to find-only mode
        const roWrapper = mountTable(makePayload({ keyboardNavigation: false, findReplaceEdit: false }))
        await settle()
        await roWrapper.find('section[data-tabula-table]').trigger('keydown', { key: 'h', ctrlKey: true })
        await settle()
        expect(roWrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
        expect(roWrapper.find('[data-tabula-replace-input]').exists()).toBe(false)
    })

    it('highlights matches in TableGrid, cycles active match, supports match case, whole cell, and selection scope', async () => {
        const wrapper = mountTable(makePayload({ keyboardNavigation: false }))
        await settle()

        const section = wrapper.find('section[data-tabula-table]')
        await section.trigger('keydown', { key: 'f', ctrlKey: true })
        await settle()

        const input = wrapper.find('[data-tabula-find-input]')
        await input.setValue('alpha')
        await flushFindSearch(wrapper)

        // 5 matches across title/notes (secret masked-text column MUST be excluded!)
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 5')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-find-active')).toBe('true')
        expect(getCell(wrapper, 'r1', 'notes').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r2', 'notes').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r3', 'notes').attributes('data-tabula-find-match')).toBe('true')
        // Masked column is NEVER matched
        expect(getCell(wrapper, 'r1', 'secret').attributes('data-tabula-find-match')).toBeUndefined()

        // Next match moves active highlight to r1:notes
        await wrapper.find('[data-tabula-find-next]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('2 of 5')
        expect(getCell(wrapper, 'r1', 'notes').attributes('data-tabula-find-active')).toBe('true')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-find-active')).toBeUndefined()

        // Prev match wraps back to 1 of 5, then 5 of 5
        await wrapper.find('[data-tabula-find-prev]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 5')
        await input.trigger('keydown', { key: 'Enter', shiftKey: true })
        await nextTick()
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('5 of 5')

        // Match case narrows to capitalized "Alpha" only? Wait: query is 'alpha' -> matches lowercase 'alpha' (2)
        await wrapper.find('[data-tabula-find-match-case]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 2')
        await wrapper.find('[data-tabula-find-match-case]').trigger('click')
        await nextTick()

        // Whole cell narrows 'Alpha-1' to exact match only
        await input.setValue('Alpha-1')
        await wrapper.find('[data-tabula-find-whole-cell]').trigger('click')
        await flushFindSearch(wrapper)
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 1')
        await wrapper.find('[data-tabula-find-whole-cell]').trigger('click')
        await nextTick()

        // Selection scope restricts matches strictly to active cell range
        dispatchPointer(getCell(wrapper, 'r1', 'title').element, 'pointerdown')
        dispatchPointer(window, 'pointerup')
        dispatchPointer(getCell(wrapper, 'r1', 'notes').element, 'pointerdown', { shiftKey: true })
        dispatchPointer(window, 'pointerup')
        await nextTick()

        await input.setValue('alpha')
        await flushFindSearch(wrapper)
        const scopeSelect = wrapper.find('[data-tabula-find-scope]')
        expect(scopeSelect.exists()).toBe(true)
        await scopeSelect.setValue('selection')
        await nextTick()

        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 2')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r1', 'notes').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r2', 'notes').attributes('data-tabula-find-match')).toBeUndefined()
        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-find-match')).toBeUndefined()
    })

    it('shows role=alert validation error for unsafe regex patterns and disables matching/replace', async () => {
        const wrapper = mountTable(makePayload({ keyboardNavigation: false }))
        await settle()

        await wrapper.find('section[data-tabula-table]').trigger('keydown', { key: 'h', ctrlKey: true })
        await settle()

        await wrapper.find('[data-tabula-find-regex]').trigger('click')
        const input = wrapper.find('[data-tabula-find-input]')

        for (const unsafe of ['(a+)+$', '(a)\\1', '(?<=foo)bar', 'a'.repeat(129)]) {
            await input.setValue(unsafe)
            await flushFindSearch(wrapper)

            const errorAlert = wrapper.find('[data-tabula-find-regex-error][role="alert"]')
            expect(errorAlert.exists()).toBe(true)
            expect(input.attributes('aria-invalid')).toBe('true')
            expect(wrapper.find('[data-tabula-find-count]').text()).toBe('0 of 0')
            expect(wrapper.find('[data-tabula-find-next]').attributes('disabled')).toBeDefined()
            expect(wrapper.find('[data-tabula-replace-all]').attributes('disabled')).toBeDefined()
            expect(wrapper.findAll('[data-tabula-find-match="true"]')).toHaveLength(0)
        }

        // Valid safe regex clears error and matches expected cells
        await input.setValue('^Alpha-\\d+$')
        await flushFindSearch(wrapper)
        expect(wrapper.find('[data-tabula-find-regex-error]').exists()).toBe(false)
        expect(input.attributes('aria-invalid')).toBeUndefined()
        expect(wrapper.find('[data-tabula-find-count]').text()).toBe('1 of 2')
        expect(getCell(wrapper, 'r1', 'title').attributes('data-tabula-find-match')).toBe('true')
        expect(getCell(wrapper, 'r3', 'title').attributes('data-tabula-find-match')).toBe('true')
    })

    it('stages Replace and Replace all into dirtyCells, respects batch cap, and excludes masked/locked cells', async () => {
        const rows = makeRows()
        rows[1]!._locked_by = {
            user_id: 'other-1',
            name: 'Peer',
            expires_at: '2026-12-23T18:05:00Z',
        }
        const wrapper = mountTable(
            makePayload({
                keyboardNavigation: false,
                lockConfig: { ttl_seconds: 60, heartbeat_seconds: 20, block_other_editors: true },
                rows,
            }),
        )
        await settle()

        await wrapper.find('section[data-tabula-table]').trigger('keydown', { key: 'h', ctrlKey: true })
        await settle()

        await wrapper.find('[data-tabula-find-input]').setValue('Alpha')
        await wrapper.find('[data-tabula-replace-input]').setValue('Omega')
        await flushFindSearch(wrapper)

        const tableVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
            rows: { value: readonly TableRow[] }
        }>(wrapper)

        // Replace single active match (r1:title)
        await wrapper.find('[data-tabula-replace-current]').trigger('click')
        await settle()
        expect(tableVm.dirtyCells.value.size).toBe(1)
        expect(tableVm.dirtyCells.value.get('r1:title')?.value).toBe('Omega-1')
        expect(rows[0]!.cells['title']).toBe('Alpha-1')

        // Replace all stages remaining editable matches, skips locked r2:notes, leaves masked r1:secret untouched
        await wrapper.find('[data-tabula-replace-all]').trigger('click')
        await settle()
        expect(tableVm.dirtyCells.value.get('r1:notes')?.value).toBe('Omega task')
        expect(tableVm.dirtyCells.value.get('r3:title')?.value).toBe('Omega-3')
        expect(tableVm.dirtyCells.value.get('r3:notes')?.value).toBe('gamma Omega')
        expect(tableVm.dirtyCells.value.has('r2:notes')).toBe(false)
        expect(tableVm.dirtyCells.value.has('r1:secret')).toBe(false)
        expect(rows[0]!.cells['secret']).toBe('Alpha-SECRET')

        // Discard via TableBatchEditBar clears staged edits cleanly
        await wrapper.find('[data-tabula-batch-discard]').trigger('click')
        await settle()
        expect(tableVm.dirtyCells.value.size).toBe(0)

        // Batch cap refusal on Replace all
        const cappedWrapper = mountTable(makePayload({ keyboardNavigation: false, maxChangesPerBatch: 2 }))
        await settle()
        await cappedWrapper.find('section[data-tabula-table]').trigger('keydown', { key: 'h', ctrlKey: true })
        await settle()
        await cappedWrapper.find('[data-tabula-find-input]').setValue('Alpha')
        await cappedWrapper.find('[data-tabula-replace-input]').setValue('Omega')
        await flushFindSearch(cappedWrapper)
        await cappedWrapper.find('[data-tabula-replace-all]').trigger('click')
        await settle()

        const cappedVm = getTableFromGrid<{
            dirtyCells: { value: ReadonlyMap<string, { value: unknown }> }
        }>(cappedWrapper)
        expect(cappedVm.dirtyCells.value.size).toBe(0)
        expect(cappedWrapper.text()).toContain('5')
        expect(cappedWrapper.text()).toContain('2')
    })

    it('preserves multi-handler keydown priority and allowWithoutKeyboardNav: false coexistence with TableTreeGridView', async () => {
        // 1) Mounted DataTable in tree view mode verifies TableTreeGridView keeps default (allowWithoutKeyboardNav: false)
        const treeWrapper = mountTable(makePayload({ keyboardNavigation: false, treeView: true }))
        await settle()
        expect(treeWrapper.find('[data-tabula-tree-grid]').exists()).toBe(true)

        const treeDelegate = bridgeRegistrations.delegates.find(
            (entry) => entry.options === undefined || entry.options.allowWithoutKeyboardNav !== true,
        )
        const findDelegate = bridgeRegistrations.delegates.find(
            (entry) => entry.options?.priority === 100,
        )
        expect(treeDelegate).toBeDefined()
        expect(treeDelegate?.options?.allowWithoutKeyboardNav).not.toBe(true)
        expect(findDelegate?.options?.allowWithoutKeyboardNav).toBe(true)

        // 2) Deterministic priority & allowWithoutKeyboardNav dispatch verification via useServerTable
        bridgeRegistrations.reset()
        const calls: string[] = []
        const scope = effectScope()
        const keyboardNavigation = shallowRef(false)
        const payload = makePayload({ keyboardNavigation: false })
        const table = scope.run(() => useServerTable(payload, { transport: createMockTransport(), syncUrl: false }))!
        const schema = computed(() => ({
            ...payload.schema,
            capabilities: { ...payload.schema.capabilities, keyboard_navigation: keyboardNavigation.value },
        }))

        const { getServerTableRuntimeBridge } = await import('../../resources/js/transports/types')
        const bridge = getServerTableRuntimeBridge(table)!

        const range = scope.run(() =>
            useGridRangeSelection({
                rowKeys: () => ['r1', 'r2'],
                colKeys: () => ['title', 'notes'],
                registerKeydownDelegate: bridge.registerKeydownDelegate,
            }),
        )!
        range.selectCell({ rowKey: 'r1', colKey: 'title' })

        scope.run(() =>
            useGridFindReplace({
                schema,
                rows: computed(() => payload.data),
                columns: computed(() => payload.schema.columns),
                dirtyCells: table.dirtyCells,
                stageSpreadsheetMutations: () => ({
                    stagedCount: 0,
                    skippedCount: 0,
                    skippedByReason: {
                        locked: 0,
                        masked: 0,
                        unauthorized: 0,
                        non_editable: 0,
                        invalid_coercion: 0,
                        out_of_bounds: 0,
                    },
                }),
                registerKeydownDelegate: bridge.registerKeydownDelegate,
            }),
        )

        // Default delegate mirroring TableTreeGridView (no options -> allowWithoutKeyboardNav: false, priority: 0)
        bridge.registerKeydownDelegate((event) => {
            calls.push(`tree:${event.key}`)
            return true
        })

        // With keyboard_navigation: false -> Ctrl+F and Shift+ArrowDown work, tree delegate MUST NOT run
        table.handleTableKeydown(
            new KeyboardEvent('keydown', { key: 'f', ctrlKey: true, cancelable: true }),
        )
        table.handleTableKeydown(
            new KeyboardEvent('keydown', { key: 'ArrowDown', shiftKey: true, cancelable: true }),
        )
        table.handleTableKeydown(
            new KeyboardEvent('keydown', { key: 'ArrowDown', cancelable: true }),
        )
        expect(calls).toEqual([])
        expect(range.focus.value).toEqual({ rowKey: 'r2', colKey: 'title' })

        // Verify higher-priority handler wins over lower-priority default handler
        bridge.registerKeydownDelegate(
            (event) => {
                if (event.key === 'ArrowRight') {
                    calls.push('high-prio')
                    return true
                }
                return false
            },
            { priority: 50, allowWithoutKeyboardNav: false },
        )

        // Switch underlying schema capability on via a second keyboard_navigation: true instance
        const navPayload = makePayload({ keyboardNavigation: true })
        const navTable = scope.run(() =>
            useServerTable(navPayload, { transport: createMockTransport(), syncUrl: false }),
        )!
        const navBridge = getServerTableRuntimeBridge(navTable)!
        const navCalls: string[] = []
        navBridge.registerKeydownDelegate((event) => {
            navCalls.push(`tree:${event.key}`)
            return true
        })
        navBridge.registerKeydownDelegate(
            (event) => {
                if (event.key === 'ArrowRight') {
                    navCalls.push('high:ArrowRight')
                    return true
                }
                return false
            },
            { priority: 50 },
        )
        navBridge.registerKeydownDelegate(
            (event) => {
                if (event.key === 'f' && event.ctrlKey) {
                    navCalls.push('find:f')
                    return true
                }
                return false
            },
            { priority: 100, allowWithoutKeyboardNav: true },
        )

        navTable.handleTableKeydown(new KeyboardEvent('keydown', { key: 'f', ctrlKey: true, cancelable: true }))
        navTable.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true }))
        navTable.handleTableKeydown(new KeyboardEvent('keydown', { key: 'ArrowDown', cancelable: true }))
        expect(navCalls).toEqual(['find:f', 'high:ArrowRight', 'tree:ArrowDown'])

        scope.stop()
    })

    it('renders TableFindReplaceBar when Ctrl+F is pressed while in tree view mode (matching Command Palette openFindBar)', async () => {
        const treeWrapper = mountTable(makePayload({ keyboardNavigation: false, treeView: true }))
        await settle()
        expect(treeWrapper.find('[data-tabula-tree-grid]').exists()).toBe(true)

        await treeWrapper.find('section[data-tabula-table]').trigger('keydown', { key: 'f', ctrlKey: true })
        await settle()
        expect(treeWrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
    })

    it('exposes Find in table and Find and replace commands in TableCommandPalette respecting find_replace_edit', async () => {
        const wrapper = mountTable(makePayload({ keyboardNavigation: false, findReplaceEdit: true }))
        await settle()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()

        const findCmd = wrapper.find('[data-tabula-command-item="utility:find"]')
        const replaceCmd = wrapper.find('[data-tabula-command-item="utility:find-replace"]')
        expect(findCmd.exists()).toBe(true)
        expect(findCmd.text()).toContain('Find in table')
        expect(replaceCmd.exists()).toBe(true)
        expect(replaceCmd.text()).toContain('Find and replace')

        // Execute "Find in table"
        await findCmd.trigger('click')
        await settle()
        expect(wrapper.find('[data-tabula-command-palette]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-replace-input]').exists()).toBe(false)

        // Execute "Find and replace"
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-command-item="utility:find-replace"]').trigger('click')
        await settle()
        expect(wrapper.find('[data-tabula-find-replace-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-replace-input]').exists()).toBe(true)

        // Read-only find hides "Find and replace" command
        const roWrapper = mountTable(makePayload({ keyboardNavigation: false, findReplaceEdit: false }))
        await settle()
        await roWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()
        expect(roWrapper.find('[data-tabula-command-item="utility:find"]').exists()).toBe(true)
        expect(roWrapper.find('[data-tabula-command-item="utility:find-replace"]').exists()).toBe(false)
    })
})

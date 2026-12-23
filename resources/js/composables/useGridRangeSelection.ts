import {
    computed,
    onScopeDispose,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue'
import type {
    GridCellCoord,
    NormalizedGridCellRange,
    UseGridRangeSelectionReturn,
} from '../types/components'
import type { KeydownDelegateOptions } from '../types/transport'
import { normalizeCellRange } from '../utils/spreadsheet'

const NON_SELECTION_TARGET_SELECTOR = [
    'input',
    'textarea',
    'select',
    'button',
    'a[href]',
    '[contenteditable="true"]',
    '[data-tabula-fill-handle]',
    '[data-tabula-stop-row-click]',
    '[data-tabula-resize-handle]',
    '[data-tabula-drag-handle]',
    '[data-tabula-column-drag-handle]',
    '[data-tabula-editable-trigger]',
    '[role="checkbox"]',
    '[role="switch"]',
].join(', ')

function isTypingElement(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false
    }
    return (
        target.tagName === 'INPUT' ||
        target.tagName === 'TEXTAREA' ||
        target.tagName === 'SELECT' ||
        target.isContentEditable
    )
}

export interface UseGridRangeSelectionOptions {
    rowKeys: MaybeRefOrGetter<readonly string[]>
    colKeys: MaybeRefOrGetter<readonly string[]>
    enabled?: MaybeRefOrGetter<boolean> | undefined
    dir?: MaybeRefOrGetter<'ltr' | 'rtl'> | undefined
    isRowSelectable?: ((rowKey: string) => boolean) | undefined
    isOverlayActive?: (() => boolean) | undefined
    getActiveCellKey?: (() => GridCellCoord | null) | undefined
    registerKeydownDelegate?:
        | ((
              delegate: (event: KeyboardEvent) => boolean | void,
              options?: KeydownDelegateOptions,
          ) => () => void)
        | undefined
}

export interface UseGridRangeSelectionExtendedReturn extends UseGridRangeSelectionReturn {
    activeCell: ComputedRef<GridCellCoord | null>
    range: ComputedRef<NormalizedGridCellRange | null>
    rangeStatusText: ComputedRef<string>
    setAnchorCell: (rowKey: string, colKey: string) => void
    extendRange: (coord: GridCellCoord) => void
    isCellSelected: (rowKey: string, colKey: string) => boolean
    isCellActive: (rowKey: string, colKey: string) => boolean
    getRangeBounds: () => NormalizedGridCellRange | null
}

/**
 * Manages rectangular grid cell range selection (click, Shift+Click, Shift+Arrow, pointer drag)
 * while coexisting cleanly with interactive cell controls, non-editable rows, and virtualized buffers.
 */
export function useGridRangeSelection(
    options: UseGridRangeSelectionOptions,
): UseGridRangeSelectionExtendedReturn {
    const anchor = shallowRef<GridCellCoord | null>(null)
    const focus = shallowRef<GridCellCoord | null>(null)
    const isDragging = shallowRef(false)

    function isEnabled(): boolean {
        return options.enabled === undefined ? true : Boolean(toValue(options.enabled))
    }

    const resolvedRowKeys = computed<readonly string[]>(() => {
        const raw = toValue(options.rowKeys)
        if (!options.isRowSelectable) {
            return raw
        }
        return raw.filter((key) => options.isRowSelectable!(key))
    })

    const resolvedColKeys = computed<readonly string[]>(() => toValue(options.colKeys))

    const rowIndexMap = computed<ReadonlyMap<string, number>>(() => {
        const map = new Map<string, number>()
        const keys = resolvedRowKeys.value
        for (let i = 0; i < keys.length; i++) {
            map.set(keys[i]!, i)
        }
        return map
    })

    const colIndexMap = computed<ReadonlyMap<string, number>>(() => {
        const map = new Map<string, number>()
        const keys = resolvedColKeys.value
        for (let i = 0; i < keys.length; i++) {
            map.set(keys[i]!, i)
        }
        return map
    })

    const activeCell = computed<GridCellCoord | null>(() => focus.value ?? anchor.value)

    const activeRange = computed<NormalizedGridCellRange | null>(() => {
        if (!isEnabled()) {
            return null
        }
        return normalizeCellRange(
            anchor.value,
            focus.value,
            resolvedRowKeys.value,
            resolvedColKeys.value,
            rowIndexMap.value,
            colIndexMap.value,
        )
    })

    const rangeStatusText = computed<string>(() => {
        const current = activeRange.value
        if (!current || current.rowKeys.length === 0 || current.colKeys.length === 0) {
            return ''
        }
        const rowCount = current.rowKeys.length
        const colCount = current.colKeys.length
        return `Selected ${rowCount} ${rowCount === 1 ? 'row' : 'rows'} by ${colCount} ${colCount === 1 ? 'column' : 'columns'}`
    })

    const selectedRowSet = computed<ReadonlySet<string>>(
        () => new Set(activeRange.value?.rowKeys ?? []),
    )
    const selectedColSet = computed<ReadonlySet<string>>(
        () => new Set(activeRange.value?.colKeys ?? []),
    )

    let pointerListenersAttached = false

    function stopDragging(): void {
        isDragging.value = false
        if (pointerListenersAttached && typeof window !== 'undefined') {
            window.removeEventListener('pointerup', handlePointerUp)
            window.removeEventListener('pointercancel', handlePointerUp)
            pointerListenersAttached = false
        }
    }

    function handlePointerUp(): void {
        stopDragging()
    }

    function attachPointerListeners(): void {
        if (pointerListenersAttached || typeof window === 'undefined') {
            return
        }
        window.addEventListener('pointerup', handlePointerUp)
        window.addEventListener('pointercancel', handlePointerUp)
        pointerListenersAttached = true
    }

    function selectCell(coord: GridCellCoord): void {
        if (!isEnabled()) {
            return
        }
        if (options.isRowSelectable && !options.isRowSelectable(coord.rowKey)) {
            return
        }
        anchor.value = { rowKey: coord.rowKey, colKey: coord.colKey }
        focus.value = { rowKey: coord.rowKey, colKey: coord.colKey }
    }

    function setAnchorCell(rowKey: string, colKey: string): void {
        selectCell({ rowKey, colKey })
    }

    function extendToCell(coord: GridCellCoord): void {
        if (!isEnabled()) {
            return
        }
        if (options.isRowSelectable && !options.isRowSelectable(coord.rowKey)) {
            return
        }
        if (anchor.value === null) {
            anchor.value = { rowKey: coord.rowKey, colKey: coord.colKey }
        }
        focus.value = { rowKey: coord.rowKey, colKey: coord.colKey }
    }

    function moveFocus(dRow: number, dCol: number, extend = false): void {
        if (!isEnabled()) {
            return
        }
        const rows = resolvedRowKeys.value
        const cols = resolvedColKeys.value
        if (rows.length === 0 || cols.length === 0) {
            return
        }

        const current = focus.value ?? anchor.value
        if (!current) {
            const firstRow = rows[0]!
            const firstCol = cols[0]!
            anchor.value = { rowKey: firstRow, colKey: firstCol }
            focus.value = { rowKey: firstRow, colKey: firstCol }
            return
        }

        const curRowIdx = rowIndexMap.value.get(current.rowKey) ?? -1
        const curColIdx = colIndexMap.value.get(current.colKey) ?? -1
        if (curRowIdx < 0 || curColIdx < 0) {
            // Anchor/focus scrolled out of virtual buffer; re-anchor to first loaded cell.
            const firstRow = rows[0]!
            const firstCol = cols[0]!
            anchor.value = { rowKey: firstRow, colKey: firstCol }
            focus.value = { rowKey: firstRow, colKey: firstCol }
            return
        }

        const nextRowIdx = Math.min(rows.length - 1, Math.max(0, curRowIdx + dRow))
        const nextColIdx = Math.min(cols.length - 1, Math.max(0, curColIdx + dCol))
        const nextCoord: GridCellCoord = {
            rowKey: rows[nextRowIdx]!,
            colKey: cols[nextColIdx]!,
        }

        if (extend) {
            extendToCell(nextCoord)
        } else {
            selectCell(nextCoord)
        }
    }

    function clearRange(): void {
        stopDragging()
        anchor.value = null
        focus.value = null
    }

    function isCellInRange(rowKey: string, colKey: string): boolean {
        return selectedRowSet.value.has(rowKey) && selectedColSet.value.has(colKey)
    }

    function isAnchorCell(rowKey: string, colKey: string): boolean {
        return (
            anchor.value !== null &&
            anchor.value.rowKey === rowKey &&
            anchor.value.colKey === colKey
        )
    }

    function isCellActive(rowKey: string, colKey: string): boolean {
        const current = activeCell.value
        return current !== null && current.rowKey === rowKey && current.colKey === colKey
    }

    function isRangeBottomRight(rowKey: string, colKey: string): boolean {
        const currentRange = activeRange.value
        if (!currentRange || currentRange.rowKeys.length === 0 || currentRange.colKeys.length === 0) {
            return false
        }
        const lastRowKey = currentRange.rowKeys[currentRange.rowKeys.length - 1]
        const lastColKey = currentRange.colKeys[currentRange.colKeys.length - 1]
        return rowKey === lastRowKey && colKey === lastColKey
    }

    function getRangeBounds(): NormalizedGridCellRange | null {
        return activeRange.value
    }

    function onCellPointerDown(event: PointerEvent, coord: GridCellCoord): void {
        if (!isEnabled() || event.button !== 0) {
            return
        }
        const target = event.target
        if (target instanceof Element && target.closest(NON_SELECTION_TARGET_SELECTOR) !== null) {
            return
        }

        if (event.shiftKey && anchor.value !== null) {
            event.preventDefault()
            extendToCell(coord)
            return
        }

        selectCell(coord)
        isDragging.value = true
        attachPointerListeners()
    }

    function onCellPointerEnter(coord: GridCellCoord): void {
        if (!isDragging.value || !isEnabled()) {
            return
        }
        extendToCell(coord)
    }

    const unregisterKeydown = options.registerKeydownDelegate?.(
        (event) => {
            if (!isEnabled() || options.isOverlayActive?.() || isTypingElement(event.target)) {
                return
            }

            if (event.key === 'Escape' && anchor.value !== null) {
                clearRange()
                event.preventDefault()
                return true
            }

            if (!event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) {
                return
            }
            if (
                event.key !== 'ArrowDown' &&
                event.key !== 'ArrowUp' &&
                event.key !== 'ArrowRight' &&
                event.key !== 'ArrowLeft'
            ) {
                return
            }
            if (anchor.value === null) {
                const fallbackCoord = options.getActiveCellKey?.()
                if (!fallbackCoord) {
                    return
                }
                selectCell(fallbackCoord)
                if (anchor.value === null) {
                    return
                }
            }

            const isRtl = toValue(options.dir) === 'rtl'
            if (event.key === 'ArrowDown') {
                event.preventDefault()
                moveFocus(1, 0, true)
                return true
            }
            if (event.key === 'ArrowUp') {
                event.preventDefault()
                moveFocus(-1, 0, true)
                return true
            }
            if (event.key === 'ArrowRight') {
                event.preventDefault()
                moveFocus(0, isRtl ? -1 : 1, true)
                return true
            }
            if (event.key === 'ArrowLeft') {
                event.preventDefault()
                moveFocus(0, isRtl ? 1 : -1, true)
                return true
            }
            return
        },
        { priority: 50, allowWithoutKeyboardNav: true },
    )

    onScopeDispose(() => {
        stopDragging()
        unregisterKeydown?.()
    })

    return {
        anchor: anchor as Readonly<Ref<GridCellCoord | null>>,
        focus: focus as Readonly<Ref<GridCellCoord | null>>,
        activeCell,
        activeRange,
        range: activeRange,
        rangeStatusText,
        isDragging: isDragging as Readonly<Ref<boolean>>,
        isCellInRange,
        isCellSelected: isCellInRange,
        isAnchorCell,
        isCellActive,
        isRangeBottomRight,
        selectCell,
        setAnchorCell,
        extendToCell,
        extendRange: extendToCell,
        moveFocus,
        clearRange,
        getRangeBounds,
        onCellPointerDown,
        onCellPointerEnter,
    }
}

<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
    type ComputedRef,
} from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type {
    EmptyStateSchema,
    PivotCalculation,
    PivotDimensionSchema,
    PivotMeasureSchema,
    PivotViewModeProps,
} from '../types/schema'
import type { FilterValue, ViewOptionValue } from '../types/state'
import type { PivotCellValue, PivotLeafColumn, PivotPayload, PivotRowNode } from '../types/wire'
import {
    PIVOT_ALL_ROWS_KEY,
    PIVOT_NULL_SEGMENT,
    PIVOT_TOTAL_COL_KEY,
    PIVOT_UNASSIGNED_KEY,
    buildNormalizedPivotViewOptions,
    buildPivotDrillThrough,
    buildPivotHeaderRows,
    extractStringArrayOption,
    flattenPivotRows,
    formatPivotCellValue,
    getPivotCalculationLabel,
    getPivotTruncationMessages,
    isPivotCellDrillable,
    isPivotTruncationActive,
    moveArrayItem,
    type FlattenedPivotRow,
} from '../utils/pivot'

type AxisDrillState = 'added' | 'unbound' | 'blocked'

interface PreparedPivotCell {
    key: string
    cellDataKey: string
    formatted: string
    drillable: boolean
    drillAriaLabel: string
    unconvertibleCount: number
    unconvertibleTooltip: string
    leaf: PivotLeafColumn
    measure: PivotMeasureSchema
}

interface PreparedPivotRowTotal {
    key: string
    dataKey: string
    formatted: string
}

interface PreparedPivotRow {
    entry: FlattenedPivotRow
    displayLabel: string
    cells: PreparedPivotCell[]
    rowTotals: PreparedPivotRowTotal[]
}

const PIVOT_WINDOW_THRESHOLD = 80
const PIVOT_ESTIMATED_ROW_HEIGHT = 36
const PIVOT_WINDOW_OVERSCAN = 12

const TOTAL_COL_SENTINEL: PivotLeafColumn = {
    path: PIVOT_TOTAL_COL_KEY,
    path_keys: [],
    label: '',
}

const ALL_ROWS_SENTINEL: PivotRowNode = {
    key: PIVOT_ALL_ROWS_KEY,
    path: PIVOT_ALL_ROWS_KEY,
    path_keys: [],
    label: '',
    depth: 0,
    dimension_key: '',
    row_count: 1,
    cells: {},
}

interface PivotTableExtensions {
    pivot?: ComputedRef<PivotPayload | null> | undefined
}

function getPivotExtensions(table: unknown): PivotTableExtensions | null {
    if (table === null || typeof table !== 'object') {
        return null
    }
    return table as PivotTableExtensions
}

const props = defineProps<ViewModeComponentProps<TCells, PivotViewModeProps>>()

const emit = defineEmits<{
    'update:view-options': [options: Record<string, ViewOptionValue>]
    'drill-through': [
        payload: {
            filters: Record<string, FilterValue>
            queryParams: Record<string, string | string[]>
            rowKeys: readonly string[]
            colKeys: readonly string[]
            measureKey: string
        },
    ]
}>()

const slots = defineSlots<{
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
}>()

const plugin = useTabulaContext()

const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const removeIcon = computed(() => resolveIcon('x', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const sortAscIcon = computed(() => resolveIcon('sortAsc', plugin.icons))
const sortDescIcon = computed(() => resolveIcon('sortDesc', plugin.icons))
const sortNeutralIcon = computed(() => resolveIcon('sortNeutral', plugin.icons))

const controlsEl = useTemplateRef<HTMLElement>('controlsEl')
const scrollContainerEl = useTemplateRef<HTMLElement>('scrollContainerEl')

const collapsedPaths = shallowRef<ReadonlySet<string>>(new Set())
const liveAnnouncement = shallowRef('')
const scrollTop = shallowRef(0)
const viewportHeight = shallowRef(560)

let isDisposed = false
let resizeObserver: ResizeObserver | null = null

onScopeDispose(() => {
    isDisposed = true
    resizeObserver?.disconnect()
    resizeObserver = null
})

const pivotExtensions = computed(() => getPivotExtensions(props.table))

const activePivot = computed<PivotPayload | null>(
    () => props.pivot ?? pivotExtensions.value?.pivot?.value ?? null,
)

const dimensions = computed<readonly PivotDimensionSchema[]>(
    () => props.viewProps?.dimensions ?? [],
)
const dimensionByKeyMap = computed<Map<string, PivotDimensionSchema>>(() => {
    const map = new Map<string, PivotDimensionSchema>()
    for (const dim of dimensions.value) {
        map.set(dim.key, dim)
    }
    return map
})

const pivotLabel = computed<string>(() => translate(props.schema, plugin.t, 'pivot.label'))
const colTotalLabel = computed<string>(() => translate(props.schema, plugin.t, 'pivot.col_total'))
const rowTotalLabel = computed<string>(() => translate(props.schema, plugin.t, 'pivot.row_total'))
const drillHintLabel = computed<string>(() =>
    translate(props.schema, plugin.t, 'pivot.drill_through_hint'),
)
const unassignedLabel = computed<string>(() =>
    translate(props.schema, plugin.t, 'grouping.unassigned'),
)
const allRowsLabel = computed<string>(() => translate(props.schema, plugin.t, 'pivot.all_rows'))
const allowDrillThrough = computed<boolean>(() => props.viewProps?.allow_drill_through === true)

const allMeasures = computed<readonly PivotMeasureSchema[]>(
    () => props.viewProps?.measures ?? [],
)

const activeRows = computed<readonly string[]>(() => {
    const fromOptions = extractStringArrayOption(
        props.viewOptions?.['rows'],
        activePivot.value?.active_rows ?? props.viewProps?.default_rows ?? [],
    )
    return fromOptions
})

const activeCols = computed<readonly string[]>(() => {
    const fromOptions = extractStringArrayOption(
        props.viewOptions?.['cols'],
        activePivot.value?.active_cols ?? props.viewProps?.default_cols ?? [],
    )
    return fromOptions
})

const activeMeasureKeys = computed<readonly string[]>(() => {
    const fromOptions = extractStringArrayOption(
        props.viewOptions?.['measures'],
        activePivot.value?.active_measures ?? props.viewProps?.default_measures ?? [],
    )
    return fromOptions
})

const effectiveMeasures = computed<readonly PivotMeasureSchema[]>(() => {
    if (activePivot.value && activePivot.value.measures.length > 0) {
        return activePivot.value.measures
    }
    const keySet = new Set(activeMeasureKeys.value)
    return allMeasures.value.filter((m) => keySet.has(m.key))
})

const allowedCalculations = computed<readonly PivotCalculation[]>(
    () => props.viewProps?.allowed_calculations ?? ['value'],
)

const activeCalculation = computed<PivotCalculation>(() => {
    const raw =
        props.viewOptions?.['calc'] ??
        activePivot.value?.calculation ??
        props.viewProps?.default_calculation ??
        'value'
    if (typeof raw === 'string' && allowedCalculations.value.includes(raw as PivotCalculation)) {
        return raw as PivotCalculation
    }
    return props.viewProps?.default_calculation ?? 'value'
})

const activeSortBy = computed<string | null>(
    () =>
        (typeof props.viewOptions?.['sort_by'] === 'string'
            ? props.viewOptions['sort_by']
            : activePivot.value?.sort_by) ?? null,
)
const activeSortDir = computed<'asc' | 'desc'>(() =>
    (props.viewOptions?.['sort_dir'] ?? activePivot.value?.sort_dir) === 'desc' ? 'desc' : 'asc',
)

const availableRowAddOptions = computed<readonly PivotDimensionSchema[]>(() =>
    dimensions.value.filter(
        (dim) => dim.axes.includes('row') && !activeRows.value.includes(dim.key),
    ),
)

const availableColAddOptions = computed<readonly PivotDimensionSchema[]>(() =>
    dimensions.value.filter(
        (dim) => dim.axes.includes('col') && !activeCols.value.includes(dim.key),
    ),
)

const maxRowDimensions = computed<number>(() => props.viewProps?.max_row_dimensions ?? 3)
const maxColDimensions = computed<number>(() => props.viewProps?.max_col_dimensions ?? 2)
const maxMeasures = computed<number>(() => props.viewProps?.max_measures ?? 4)

const headerRows = computed(() =>
    activePivot.value ? buildPivotHeaderRows(activePivot.value.column_headers) : [],
)

const leafColumns = computed<readonly PivotLeafColumn[]>(() => {
    if (!activePivot.value) {
        return []
    }
    if (activePivot.value.leaf_columns.length > 0) {
        return activePivot.value.leaf_columns
    }
    return [
        {
            path: PIVOT_TOTAL_COL_KEY,
            path_keys: [],
            label: translate(props.schema, plugin.t, 'pivot.col_total'),
        },
    ]
})

const showRowTotalsColumn = computed<boolean>(
    () =>
        props.viewProps?.show_row_totals === true &&
        activePivot.value !== null &&
        activePivot.value.active_cols.length > 0 &&
        !(
            leafColumns.value.length === 1 &&
            leafColumns.value[0]?.path === PIVOT_TOTAL_COL_KEY
        ),
)

const showFooterTotals = computed<boolean>(
    () =>
        activePivot.value !== null &&
        activePivot.value.rows.length > 0 &&
        ((props.viewProps?.show_col_totals === true && activePivot.value.column_totals !== undefined) ||
            (props.viewProps?.show_grand_total === true &&
                activePivot.value.grand_total !== undefined)),
)

const showMeasureSubHeader = computed<boolean>(
    () => effectiveMeasures.value.length > 1 || headerRows.value.length === 0,
)

const flattenedRows = computed(() =>
    activePivot.value ? flattenPivotRows(activePivot.value.rows, collapsedPaths.value) : [],
)

const truncationMessages = computed<string[]>(() =>
    isPivotTruncationActive(activePivot.value)
        ? getPivotTruncationMessages(activePivot.value, props.schema, plugin.t)
        : [],
)

const isUnsupportedDatasource = computed<boolean>(
    () => activePivot.value?.unsupported_reason === 'unsupported_datasource',
)

const isInitialLoading = computed<boolean>(
    () => activePivot.value === null && props.isFetching && !props.table.isError.value,
)

const isRefetching = computed<boolean>(
    () => activePivot.value !== null && (props.isFetching || props.isPlaceholderData),
)

const isEmpty = computed<boolean>(
    () =>
        !isInitialLoading.value &&
        !isUnsupportedDatasource.value &&
        !props.table.isError.value &&
        (activePivot.value === null ||
            activePivot.value.matched_rows === 0 ||
            activePivot.value.rows.length === 0),
)

const cornerRowSpan = computed<number>(
    () => Math.max(1, headerRows.value.length) + (showMeasureSubHeader.value && headerRows.value.length > 0 ? 1 : 0),
)

const totalTableColCount = computed<number>(() => {
    const measureCount = Math.max(1, effectiveMeasures.value.length)
    return (
        1 +
        leafColumns.value.length * measureCount +
        (showRowTotalsColumn.value ? measureCount : 0)
    )
})

const isWindowed = computed<boolean>(() => flattenedRows.value.length > PIVOT_WINDOW_THRESHOLD)

const windowRange = computed<{
    start: number
    end: number
    topHeight: number
    bottomHeight: number
}>((prev) => {
    const total = flattenedRows.value.length
    let start = 0
    let end = total
    let topHeight = 0
    let bottomHeight = 0
    if (isWindowed.value) {
        start = Math.max(
            0,
            Math.floor(scrollTop.value / PIVOT_ESTIMATED_ROW_HEIGHT) - PIVOT_WINDOW_OVERSCAN,
        )
        const visibleCount =
            Math.ceil(Math.max(viewportHeight.value, 240) / PIVOT_ESTIMATED_ROW_HEIGHT) +
            PIVOT_WINDOW_OVERSCAN * 2
        end = Math.min(total, start + visibleCount)
        topHeight = start * PIVOT_ESTIMATED_ROW_HEIGHT
        bottomHeight = Math.max(0, (total - end) * PIVOT_ESTIMATED_ROW_HEIGHT)
    }
    if (
        prev !== undefined &&
        prev.start === start &&
        prev.end === end &&
        prev.topHeight === topHeight &&
        prev.bottomHeight === bottomHeight
    ) {
        return prev
    }
    return { start, end, topHeight, bottomHeight }
})

watch(
    scrollContainerEl,
    (el) => {
        resizeObserver?.disconnect()
        resizeObserver = null
        if (!el) return
        if (el.clientHeight > 0) {
            viewportHeight.value = el.clientHeight
        }
        scrollTop.value = el.scrollTop
        if (typeof ResizeObserver !== 'undefined') {
            resizeObserver = new ResizeObserver((entries) => {
                const entry = entries[0]
                if (entry && entry.contentRect.height > 0) {
                    viewportHeight.value = entry.contentRect.height
                }
            })
            resizeObserver.observe(el)
        }
    },
    { flush: 'post' },
)

watch(
    () => flattenedRows.value.length,
    (total) => {
        const maxScroll = Math.max(0, total * PIVOT_ESTIMATED_ROW_HEIGHT - viewportHeight.value)
        if (scrollTop.value > maxScroll) {
            scrollTop.value = maxScroll
        }
    },
)

function onMatrixScroll(event: Event): void {
    const target = event.target
    if (target instanceof HTMLElement) {
        scrollTop.value = target.scrollTop
    }
}

function getDimensionLabel(key: string): string {
    return dimensionByKeyMap.value.get(key)?.label ?? key
}

function getColDisplayLabel(leafCol: PivotLeafColumn): string {
    return leafCol.path === PIVOT_TOTAL_COL_KEY ? colTotalLabel.value : leafCol.label
}

function getMeasureSortAriaLabel(leafCol: PivotLeafColumn, measure: PivotMeasureSchema): string {
    return `${getColDisplayLabel(leafCol)} — ${measure.label}`
}

function getRowDisplayLabel(node: PivotRowNode): string {
    if (node.key === PIVOT_ALL_ROWS_KEY || node.path === PIVOT_ALL_ROWS_KEY) {
        return allRowsLabel.value
    }
    if (node.key === '') {
        return unassignedLabel.value
    }
    return node.label
}

function findDimChip(axis: 'row' | 'col', key: string): HTMLElement | null {
    const root = controlsEl.value
    if (!root) return null
    const selector =
        axis === 'row' ? '[data-tabula-pivot-row-dim]' : '[data-tabula-pivot-col-dim]'
    const dataKey = axis === 'row' ? 'tabulaPivotRowDim' : 'tabulaPivotColDim'
    for (const el of root.querySelectorAll<HTMLElement>(selector)) {
        if (el.dataset[dataKey] === key) {
            return el
        }
    }
    return null
}

async function restoreDimFocusAfterRemove(
    axis: 'row' | 'col',
    remainingKeys: readonly string[],
    removedIndex: number,
): Promise<void> {
    await nextTick()
    if (isDisposed || !controlsEl.value) return
    const targetKey = remainingKeys[removedIndex] ?? remainingKeys[removedIndex - 1]
    if (targetKey !== undefined) {
        const chip = findDimChip(axis, targetKey)
        const removeBtn = chip?.querySelector<HTMLButtonElement>('[data-tabula-pivot-remove]')
        if (removeBtn) {
            removeBtn.focus()
            return
        }
    }
    const addSelector =
        axis === 'row' ? '[data-tabula-pivot-add-row]' : '[data-tabula-pivot-add-col]'
    controlsEl.value.querySelector<HTMLElement>(addSelector)?.focus()
}

async function restoreDimFocusAfterMove(
    axis: 'row' | 'col',
    key: string,
    direction: -1 | 1,
): Promise<void> {
    await nextTick()
    if (isDisposed || !controlsEl.value) return
    const chip = findDimChip(axis, key)
    if (!chip) return
    const preferred = direction === -1 ? 'up' : 'down'
    const fallback = direction === -1 ? 'down' : 'up'
    const target =
        chip.querySelector<HTMLButtonElement>(`[data-tabula-pivot-move="${preferred}"]`) ??
        chip.querySelector<HTMLButtonElement>(`[data-tabula-pivot-move="${fallback}"]`) ??
        chip.querySelector<HTMLButtonElement>('[data-tabula-pivot-remove]')
    target?.focus()
}

function emitOptionsUpdate(
    patch: Parameters<typeof buildNormalizedPivotViewOptions>[2],
    announcement?: string,
): void {
    const baseOptions: Record<string, ViewOptionValue> = {
        rows: [...activeRows.value],
        cols: [...activeCols.value],
        measures: [...activeMeasureKeys.value],
        calc: activeCalculation.value,
        ...(activeSortBy.value !== null
            ? { sort_by: activeSortBy.value, sort_dir: activeSortDir.value }
            : {}),
        ...(props.viewOptions ?? {}),
    }
    const next = buildNormalizedPivotViewOptions(baseOptions, props.viewProps, patch)
    emit('update:view-options', next)
    if (announcement) {
        liveAnnouncement.value = announcement
    }
}

function onAddRowDim(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) return
    const key = target.value.trim()
    target.value = ''
    if (key === '') return
    emitOptionsUpdate(
        { rows: [...activeRows.value, key] },
        `${translate(props.schema, plugin.t, 'pivot.rows')}: ${getDimensionLabel(key)}`,
    )
}

function onRemoveRowDim(key: string): void {
    const removedIndex = activeRows.value.indexOf(key)
    const remaining = activeRows.value.filter((entry) => entry !== key)
    emitOptionsUpdate(
        { rows: remaining },
        `${translate(props.schema, plugin.t, 'pivot.rows')}: removed ${getDimensionLabel(key)}`,
    )
    void restoreDimFocusAfterRemove('row', remaining, removedIndex >= 0 ? removedIndex : 0)
}

function onMoveRowDim(index: number, direction: -1 | 1): void {
    const movedKey = activeRows.value[index]
    emitOptionsUpdate({ rows: moveArrayItem(activeRows.value, index, direction) })
    if (movedKey !== undefined) {
        void restoreDimFocusAfterMove('row', movedKey, direction)
    }
}

function onAddColDim(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) return
    const key = target.value.trim()
    target.value = ''
    if (key === '') return
    emitOptionsUpdate(
        { cols: [...activeCols.value, key] },
        `${translate(props.schema, plugin.t, 'pivot.columns')}: ${getDimensionLabel(key)}`,
    )
}

function onRemoveColDim(key: string): void {
    const removedIndex = activeCols.value.indexOf(key)
    const remaining = activeCols.value.filter((entry) => entry !== key)
    emitOptionsUpdate(
        { cols: remaining },
        `${translate(props.schema, plugin.t, 'pivot.columns')}: removed ${getDimensionLabel(key)}`,
    )
    void restoreDimFocusAfterRemove('col', remaining, removedIndex >= 0 ? removedIndex : 0)
}

function onMoveColDim(index: number, direction: -1 | 1): void {
    const movedKey = activeCols.value[index]
    emitOptionsUpdate({ cols: moveArrayItem(activeCols.value, index, direction) })
    if (movedKey !== undefined) {
        void restoreDimFocusAfterMove('col', movedKey, direction)
    }
}

function onToggleMeasure(measureKey: string): void {
    const isActive = activeMeasureKeys.value.includes(measureKey)
    if (isActive && activeMeasureKeys.value.length <= 1) {
        return
    }
    if (!isActive && activeMeasureKeys.value.length >= maxMeasures.value) {
        return
    }
    const next = isActive
        ? activeMeasureKeys.value.filter((key) => key !== measureKey)
        : [...activeMeasureKeys.value, measureKey]
    emitOptionsUpdate({ measures: next })
}

function onCalculationChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) return
    const calc = target.value as PivotCalculation
    emitOptionsUpdate(
        { calc },
        `${translate(props.schema, plugin.t, 'pivot.calculation')}: ${getPivotCalculationLabel(calc, props.schema, plugin.t)}`,
    )
}

function onToggleSort(sortKey: string): void {
    const nextDir: 'asc' | 'desc' =
        activeSortBy.value === sortKey && activeSortDir.value === 'asc' ? 'desc' : 'asc'
    emitOptionsUpdate({ sort_by: sortKey, sort_dir: nextDir })
}

function getAriaSort(sortKey: string): 'ascending' | 'descending' | 'none' {
    if (activeSortBy.value !== sortKey) {
        return 'none'
    }
    return activeSortDir.value === 'asc' ? 'ascending' : 'descending'
}

function getSortIcon(sortKey: string) {
    if (activeSortBy.value !== sortKey) {
        return sortNeutralIcon.value
    }
    return activeSortDir.value === 'asc' ? sortAscIcon.value : sortDescIcon.value
}

function toggleRowCollapse(node: PivotRowNode): void {
    const next = new Set(collapsedPaths.value)
    if (next.has(node.path)) {
        next.delete(node.path)
        liveAnnouncement.value = `Expanded ${getRowDisplayLabel(node)}`
    } else {
        next.add(node.path)
        liveAnnouncement.value = `Collapsed ${getRowDisplayLabel(node)}`
    }
    collapsedPaths.value = next
}

function formatCell(
    cell: PivotCellValue | null | undefined,
    measure: PivotMeasureSchema,
): string {
    return formatPivotCellValue(
        cell,
        measure,
        activeCalculation.value,
        props.schema.locale,
        plugin.formatters,
    )
}

const leafColDrillStates = computed<Map<string, AxisDrillState>>(() => {
    const map = new Map<string, AxisDrillState>()
    const pivot = activePivot.value
    if (!pivot || !allowDrillThrough.value) {
        return map
    }
    const activeColsArr = pivot.active_cols
    const dims = dimensions.value
    const dimMap = dimensionByKeyMap.value
    for (const leaf of leafColumns.value) {
        if (leaf.path === PIVOT_TOTAL_COL_KEY || activeColsArr.length === 0) {
            map.set(leaf.path, 'unbound')
            continue
        }
        const limit = Math.min(activeColsArr.length, leaf.path_keys.length)
        let hasBound = false
        let hasUnassigned = false
        for (let i = 0; i < limit; i += 1) {
            const dimKey = activeColsArr[i]
            if (!dimKey) continue
            const dim = dimMap.get(dimKey)
            if (!dim?.drill_through) continue
            hasBound = true
            const seg = leaf.path_keys[i]
            if (seg === undefined || seg === PIVOT_UNASSIGNED_KEY || seg === PIVOT_NULL_SEGMENT) {
                hasUnassigned = true
                break
            }
        }
        if (hasUnassigned) {
            map.set(leaf.path, 'blocked')
        } else if (!hasBound) {
            map.set(leaf.path, 'unbound')
        } else {
            map.set(
                leaf.path,
                isPivotCellDrillable(ALL_ROWS_SENTINEL, leaf, pivot.active_rows, activeColsArr, dims, true)
                    ? 'added'
                    : 'blocked',
            )
        }
    }
    return map
})

function computeRowDrillState(rowNode: PivotRowNode, pivot: PivotPayload): AxisDrillState {
    if (!allowDrillThrough.value || rowNode.row_count === 0) {
        return 'blocked'
    }
    if (rowNode.key === PIVOT_ALL_ROWS_KEY || rowNode.path === PIVOT_ALL_ROWS_KEY) {
        return 'unbound'
    }
    const activeRowsArr = pivot.active_rows
    const dimMap = dimensionByKeyMap.value
    const limit = Math.min(activeRowsArr.length, rowNode.path_keys.length)
    let hasBound = false
    for (let i = 0; i < limit; i += 1) {
        const dimKey = activeRowsArr[i]
        if (!dimKey) continue
        const dim = dimMap.get(dimKey)
        if (!dim?.drill_through) continue
        hasBound = true
        const seg = rowNode.path_keys[i]
        if (seg === undefined || seg === PIVOT_UNASSIGNED_KEY || seg === PIVOT_NULL_SEGMENT) {
            return 'blocked'
        }
    }
    if (!hasBound) {
        return 'unbound'
    }
    return isPivotCellDrillable(
        rowNode,
        TOTAL_COL_SENTINEL,
        activeRowsArr,
        [],
        dimensions.value,
        true,
    )
        ? 'added'
        : 'blocked'
}

const preparedVisibleRows = computed<PreparedPivotRow[]>(() => {
    const pivot = activePivot.value
    if (!pivot) {
        return []
    }
    const slice = flattenedRows.value.slice(windowRange.value.start, windowRange.value.end)
    const leaves = leafColumns.value
    const measures = effectiveMeasures.value
    const colStates = leafColDrillStates.value
    const includeRowTotals = showRowTotalsColumn.value
    const tooltipCache = new Map<number, string>()

    const resolveTooltip = (count: number): string => {
        if (count <= 0) return ''
        const cached = tooltipCache.get(count)
        if (cached !== undefined) return cached
        const text = getUnconvertibleTooltip(count)
        tooltipCache.set(count, text)
        return text
    }

    return slice.map((entry) => {
        const rowNode = entry.node
        const displayLabel = getRowDisplayLabel(rowNode)
        const rowState = computeRowDrillState(rowNode, pivot)
        const cells: PreparedPivotCell[] = []

        for (const leaf of leaves) {
            const colState = colStates.get(leaf.path) ?? 'unbound'
            const rowCellsForLeaf = rowNode.cells[leaf.path]
            for (const measure of measures) {
                const cell = rowCellsForLeaf?.[measure.key] ?? null
                const formatted = formatCell(cell, measure)
                const drillable =
                    rowState !== 'blocked' &&
                    colState !== 'blocked' &&
                    (rowState === 'added' || colState === 'added') &&
                    !(cell && cell.count === 0)
                const unconvertibleCount = cell?.unconvertible_count ?? 0
                const unconvertibleTooltip = resolveTooltip(unconvertibleCount)
                const drillAriaLabel = drillable
                    ? getCellDrillAriaLabel(
                          rowNode,
                          leaf,
                          measure,
                          formatted,
                          unconvertibleTooltip,
                      )
                    : ''
                cells.push({
                    key: `${rowNode.path}-${leaf.path}-${measure.key}`,
                    cellDataKey: `${rowNode.path}|${leaf.path}|${measure.key}`,
                    formatted,
                    drillable,
                    drillAriaLabel,
                    unconvertibleCount,
                    unconvertibleTooltip,
                    leaf,
                    measure,
                })
            }
        }

        const rowTotals: PreparedPivotRowTotal[] = includeRowTotals
            ? measures.map((measure) => ({
                  key: `rtot-${rowNode.path}-${measure.key}`,
                  dataKey: `${rowNode.path}|${measure.key}`,
                  formatted: formatCell(rowNode.totals?.[measure.key] ?? null, measure),
              }))
            : []

        return {
            entry,
            displayLabel,
            cells,
            rowTotals,
        }
    })
})

const preparedFooterColTotals = computed(() => {
    const pivot = activePivot.value
    if (!pivot || !showFooterTotals.value) {
        return []
    }
    const items: Array<{ key: string; dataKey: string; formatted: string }> = []
    for (const leaf of leafColumns.value) {
        for (const measure of effectiveMeasures.value) {
            const cell =
                leaf.path === PIVOT_TOTAL_COL_KEY
                    ? (pivot.grand_total?.[measure.key] ?? null)
                    : (pivot.column_totals?.[leaf.path]?.[measure.key] ?? null)
            items.push({
                key: `ft-${leaf.path}-${measure.key}`,
                dataKey: `${leaf.path}|${measure.key}`,
                formatted: formatCell(cell, measure),
            })
        }
    }
    return items
})

const preparedFooterGrandTotals = computed(() => {
    const pivot = activePivot.value
    if (!pivot || !showFooterTotals.value || !showRowTotalsColumn.value) {
        return []
    }
    return effectiveMeasures.value.map((measure) => ({
        key: `gt-${measure.key}`,
        dataKey: measure.key,
        formatted: formatCell(pivot.grand_total?.[measure.key] ?? null, measure),
    }))
})

function onDrillCell(
    rowNode: PivotRowNode,
    leafCol: PivotLeafColumn,
    measureKey: string,
): void {
    if (!activePivot.value) {
        return
    }
    const result = buildPivotDrillThrough(
        rowNode,
        leafCol,
        activePivot.value.active_rows,
        activePivot.value.active_cols,
        dimensions.value,
        allowDrillThrough.value,
        props.table.queryState.value.filters,
    )
    if (!result) {
        return
    }
    emit('drill-through', {
        ...result,
        measureKey,
    })
}

function getCellDrillAriaLabel(
    rowNode: PivotRowNode,
    leafCol: PivotLeafColumn,
    measure: PivotMeasureSchema,
    formatted: string,
    unconvertibleTooltip = '',
): string {
    const base = `${getRowDisplayLabel(rowNode)}, ${getColDisplayLabel(leafCol)}, ${measure.label}: ${formatted}. ${drillHintLabel.value}`
    return unconvertibleTooltip !== '' ? `${base} ${unconvertibleTooltip}` : base
}

function getUnconvertibleTooltip(unconvertibleCount: number): string {
    const targetCurrency =
        props.meta.fx?.reporting_currency ??
        props.schema.fx?.default_currency ??
        ''
    return translate(props.schema, plugin.t, 'fx.unconvertible_count', {
        count: unconvertibleCount,
        currency: targetCurrency,
    })
}
</script>

<template>
    <section
        data-tabula-pivot-view
        :aria-label="pivotLabel"
        class="flex flex-col gap-3 p-4 sm:p-5"
        :class="props.ui?.pivotView"
    >
        <!-- Controls Bar -->
        <div
            ref="controlsEl"
            data-tabula-pivot-controls
            class="flex flex-wrap items-start gap-3 rounded-lg border border-tabula-border bg-tabula-surface-subtle/60 p-3 text-xs"
        >
            <!-- Row Dimensions -->
            <div class="flex min-w-44 flex-1 flex-col gap-1.5">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'pivot.rows') }}
                </span>
                <div class="flex flex-wrap items-center gap-1">
                    <div
                        v-for="(key, idx) in activeRows"
                        :key="key"
                        :data-tabula-pivot-row-dim="key"
                        class="inline-flex items-center gap-0.5 rounded-md border border-tabula-border bg-tabula-surface ps-2 pe-0.5 py-0.5 font-medium text-tabula-text"
                    >
                        <span class="me-1">{{ getDimensionLabel(key) }}</span>
                        <button
                            v-if="idx > 0"
                            type="button"
                            data-tabula-pivot-move="up"
                            :aria-label="`Move ${getDimensionLabel(key)} up`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onMoveRowDim(idx, -1)"
                        >
                            <component :is="arrowUpIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                        <button
                            v-if="idx < activeRows.length - 1"
                            type="button"
                            data-tabula-pivot-move="down"
                            :aria-label="`Move ${getDimensionLabel(key)} down`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onMoveRowDim(idx, 1)"
                        >
                            <component :is="arrowDownIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            data-tabula-pivot-remove
                            :aria-label="`Remove row dimension ${getDimensionLabel(key)}`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onRemoveRowDim(key)"
                        >
                            <component :is="removeIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                    </div>

                    <select
                        v-if="activeRows.length < maxRowDimensions && availableRowAddOptions.length > 0"
                        data-tabula-pivot-add-row
                        :aria-label="`Add ${translate(props.schema, plugin.t, 'pivot.rows')}`"
                        class="min-h-8 rounded-md border border-dashed border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @change="onAddRowDim"
                    >
                        <option value="">+ {{ translate(props.schema, plugin.t, 'pivot.rows') }}</option>
                        <option
                            v-for="opt in availableRowAddOptions"
                            :key="opt.key"
                            :value="opt.key"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                </div>
            </div>

            <!-- Column Dimensions -->
            <div class="flex min-w-44 flex-1 flex-col gap-1.5">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'pivot.columns') }}
                </span>
                <div class="flex flex-wrap items-center gap-1">
                    <div
                        v-for="(key, idx) in activeCols"
                        :key="key"
                        :data-tabula-pivot-col-dim="key"
                        class="inline-flex items-center gap-0.5 rounded-md border border-tabula-border bg-tabula-surface ps-2 pe-0.5 py-0.5 font-medium text-tabula-text"
                    >
                        <span class="me-1">{{ getDimensionLabel(key) }}</span>
                        <button
                            v-if="idx > 0"
                            type="button"
                            data-tabula-pivot-move="up"
                            :aria-label="`Move ${getDimensionLabel(key)} up`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onMoveColDim(idx, -1)"
                        >
                            <component :is="arrowUpIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                        <button
                            v-if="idx < activeCols.length - 1"
                            type="button"
                            data-tabula-pivot-move="down"
                            :aria-label="`Move ${getDimensionLabel(key)} down`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onMoveColDim(idx, 1)"
                        >
                            <component :is="arrowDownIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            data-tabula-pivot-remove
                            :aria-label="`Remove column dimension ${getDimensionLabel(key)}`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onRemoveColDim(key)"
                        >
                            <component :is="removeIcon" class="h-3 w-3" aria-hidden="true" />
                        </button>
                    </div>

                    <select
                        v-if="activeCols.length < maxColDimensions && availableColAddOptions.length > 0"
                        data-tabula-pivot-add-col
                        :aria-label="`Add ${translate(props.schema, plugin.t, 'pivot.columns')}`"
                        class="min-h-8 rounded-md border border-dashed border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @change="onAddColDim"
                    >
                        <option value="">+ {{ translate(props.schema, plugin.t, 'pivot.columns') }}</option>
                        <option
                            v-for="opt in availableColAddOptions"
                            :key="opt.key"
                            :value="opt.key"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                </div>
            </div>

            <!-- Measures -->
            <div v-if="allMeasures.length > 0" class="flex flex-col gap-1.5">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'pivot.measures') }}
                </span>
                <div class="flex flex-wrap items-center gap-1" role="group" :aria-label="translate(props.schema, plugin.t, 'pivot.measures')">
                    <button
                        v-for="measure in allMeasures"
                        :key="measure.key"
                        type="button"
                        :data-tabula-pivot-measure="measure.key"
                        :aria-pressed="activeMeasureKeys.includes(measure.key)"
                        :disabled="
                            (activeMeasureKeys.includes(measure.key) &&
                                activeMeasureKeys.length <= 1) ||
                            (!activeMeasureKeys.includes(measure.key) &&
                                activeMeasureKeys.length >= maxMeasures)
                        "
                        class="inline-flex min-h-8 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                        :class="
                            activeMeasureKeys.includes(measure.key)
                                ? 'border-tabula-accent bg-tabula-accent/15 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text'
                        "
                        @click="onToggleMeasure(measure.key)"
                    >
                        {{ measure.label }}
                    </button>
                </div>
            </div>

            <!-- Calculation Selector -->
            <label v-if="allowedCalculations.length > 1" class="flex flex-col gap-1.5">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'pivot.calculation') }}
                </span>
                <select
                    data-tabula-pivot-calc
                    :value="activeCalculation"
                    class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text shadow-2xs focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onCalculationChange"
                >
                    <option
                        v-for="calc in allowedCalculations"
                        :key="calc"
                        :value="calc"
                    >
                        {{ getPivotCalculationLabel(calc, props.schema, plugin.t) }}
                    </option>
                </select>
            </label>
        </div>

        <!-- Truncation Warning -->
        <div
            v-if="truncationMessages.length > 0"
            data-tabula-pivot-truncated
            role="status"
            class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
        >
            <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <ul class="space-y-0.5">
                <li v-for="(msg, idx) in truncationMessages" :key="idx">
                    {{ msg }}
                </li>
            </ul>
        </div>

        <!-- Error State -->
        <div
            v-if="props.table.isError.value"
            data-tabula-pivot-error
            role="alert"
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
        >
            <span>{{ props.table.error.value?.message ?? translate(props.schema, plugin.t, 'errors.generic') }}</span>
            <button
                type="button"
                class="inline-flex min-h-8 items-center rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-700"
                @click="props.table.retry()"
            >
                {{ translate(props.schema, plugin.t, 'errors.retry') }}
            </button>
        </div>

        <!-- Unsupported DataSource State -->
        <div
            v-else-if="isUnsupportedDatasource"
            data-tabula-pivot-unsupported
            role="status"
            class="flex items-center gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle px-4 py-6 text-xs text-tabula-muted"
        >
            <component :is="alertIcon" class="h-4 w-4 shrink-0" aria-hidden="true" />
            <span>{{ translate(props.schema, plugin.t, 'pivot.unsupported_datasource') }}</span>
        </div>

        <!-- Initial Loading Skeleton -->
        <div
            v-else-if="isInitialLoading"
            data-tabula-pivot-skeleton
            aria-busy="true"
            class="overflow-hidden rounded-lg border border-tabula-border bg-tabula-surface"
        >
            <span class="sr-only">{{ translate(props.schema, plugin.t, 'accessibility.loading') }}</span>
            <div class="grid grid-cols-4 gap-px bg-tabula-border">
                <div
                    v-for="n in 16"
                    :key="n"
                    class="h-10 animate-pulse bg-tabula-surface-subtle/80 motion-reduce:animate-none"
                />
            </div>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="isEmpty"
            data-tabula-pivot-empty
            class="rounded-lg border border-tabula-border bg-tabula-surface px-4 py-10 text-center"
        >
            <TableEmptyState
                :schema="props.schema"
                :has-active-filters="props.table.hasActiveFilters.value"
                :empty-state="{
                    ...props.schema.empty_state,
                    description: translate(props.schema, plugin.t, 'pivot.empty'),
                }"
                :on-clear-filters="() => props.table.clearAllFilters()"
                :show-actions="true"
            >
                <template v-if="slots.empty" #empty="slotProps">
                    <slot name="empty" v-bind="slotProps" />
                </template>
            </TableEmptyState>
        </div>

        <!-- Pivot Matrix -->
        <div
            v-else-if="activePivot"
            ref="scrollContainerEl"
            role="region"
            tabindex="0"
            :aria-label="`${pivotLabel} matrix`"
            :aria-busy="isRefetching"
            class="max-h-[70vh] overflow-auto scroll-pt-24 scroll-pb-12 scroll-ps-48 rounded-lg border border-tabula-border bg-tabula-surface transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent"
            :class="isRefetching ? 'opacity-60' : ''"
            @scroll="onMatrixScroll"
        >
            <table class="w-full border-separate border-spacing-0 text-xs">
                <thead class="sticky top-0 z-20 bg-tabula-surface-subtle">
                    <template v-if="headerRows.length > 0">
                        <tr
                            v-for="(headerRow, rIdx) in headerRows"
                            :key="`pivot-hdr-${rIdx}`"
                        >
                            <th
                                v-if="rIdx === 0"
                                scope="col"
                                :rowspan="cornerRowSpan"
                                :aria-sort="getAriaSort('label')"
                                class="sticky start-0 z-30 min-w-44 border-b border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-start font-semibold text-tabula-text"
                            >
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onToggleSort('label')"
                                >
                                    <span>
                                        {{
                                            activeRows.length > 0
                                                ? activeRows.map(getDimensionLabel).join(' / ')
                                                : allRowsLabel
                                        }}
                                    </span>
                                    <component :is="getSortIcon('label')" class="h-3 w-3 text-tabula-muted" aria-hidden="true" />
                                </button>
                            </th>

                            <th
                                v-for="cell in headerRow"
                                :key="`${rIdx}-${cell.node.path}`"
                                :scope="cell.colSpan * Math.max(1, effectiveMeasures.length) > 1 ? 'colgroup' : 'col'"
                                :colspan="cell.colSpan * Math.max(1, effectiveMeasures.length)"
                                :rowspan="cell.rowSpan"
                                class="border-b border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-center font-semibold text-tabula-text"
                            >
                                {{ cell.node.key === '' ? unassignedLabel : cell.node.label }}
                            </th>

                            <th
                                v-if="rIdx === 0 && showRowTotalsColumn"
                                :scope="Math.max(1, effectiveMeasures.length) > 1 ? 'colgroup' : 'col'"
                                :colspan="Math.max(1, effectiveMeasures.length)"
                                :rowspan="showMeasureSubHeader ? headerRows.length : cornerRowSpan"
                                :aria-sort="
                                    effectiveMeasures.length === 1 && effectiveMeasures[0]
                                        ? getAriaSort(`total:${effectiveMeasures[0].key}`)
                                        : undefined
                                "
                                class="border-b border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-end font-semibold text-tabula-text"
                            >
                                <button
                                    v-if="effectiveMeasures.length === 1 && effectiveMeasures[0]"
                                    type="button"
                                    class="inline-flex items-center justify-end gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onToggleSort(`total:${effectiveMeasures[0].key}`)"
                                >
                                    <span>{{ rowTotalLabel }}</span>
                                    <component
                                        :is="getSortIcon(`total:${effectiveMeasures[0].key}`)"
                                        class="h-3 w-3 text-tabula-muted"
                                        aria-hidden="true"
                                    />
                                </button>
                                <span v-else>{{ rowTotalLabel }}</span>
                            </th>
                        </tr>

                        <tr v-if="showMeasureSubHeader">
                            <template v-for="leaf in leafColumns" :key="`sub-${leaf.path}`">
                                <th
                                    v-for="measure in effectiveMeasures"
                                    :key="`sub-${leaf.path}-${measure.key}`"
                                    scope="col"
                                    :aria-sort="getAriaSort(`col:${leaf.path}:${measure.key}`)"
                                    class="border-b border-e border-tabula-border bg-tabula-surface-subtle px-2.5 py-1.5 text-end font-medium text-tabula-muted"
                                >
                                    <button
                                        type="button"
                                        :aria-label="getMeasureSortAriaLabel(leaf, measure)"
                                        class="inline-flex items-center justify-end gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="onToggleSort(`col:${leaf.path}:${measure.key}`)"
                                    >
                                        <span>{{ measure.label }}</span>
                                        <component
                                            :is="getSortIcon(`col:${leaf.path}:${measure.key}`)"
                                            class="h-3 w-3"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                            </template>

                            <template v-if="showRowTotalsColumn">
                                <th
                                    v-for="measure in effectiveMeasures"
                                    :key="`sub-total-${measure.key}`"
                                    scope="col"
                                    :aria-sort="getAriaSort(`total:${measure.key}`)"
                                    class="border-b border-tabula-border bg-tabula-surface-subtle px-2.5 py-1.5 text-end font-semibold text-tabula-text"
                                >
                                    <button
                                        type="button"
                                        :aria-label="`${rowTotalLabel} — ${measure.label}`"
                                        class="inline-flex items-center justify-end gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="onToggleSort(`total:${measure.key}`)"
                                    >
                                        <span>{{ measure.label }}</span>
                                        <component
                                            :is="getSortIcon(`total:${measure.key}`)"
                                            class="h-3 w-3 text-tabula-muted"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </th>
                            </template>
                        </tr>
                    </template>

                    <tr v-else>
                        <th
                            scope="col"
                            :aria-sort="getAriaSort('label')"
                            class="sticky start-0 z-30 min-w-44 border-b border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-start font-semibold text-tabula-text"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onToggleSort('label')"
                            >
                                <span>
                                    {{
                                        activeRows.length > 0
                                            ? activeRows.map(getDimensionLabel).join(' / ')
                                            : allRowsLabel
                                    }}
                                </span>
                                <component :is="getSortIcon('label')" class="h-3 w-3 text-tabula-muted" aria-hidden="true" />
                            </button>
                        </th>

                        <th
                            v-for="measure in effectiveMeasures"
                            :key="`flat-m-${measure.key}`"
                            scope="col"
                            :aria-sort="getAriaSort(`total:${measure.key}`)"
                            class="border-b border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-end font-semibold text-tabula-text last:border-e-0"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center justify-end gap-1 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onToggleSort(`total:${measure.key}`)"
                            >
                                <span>{{ measure.label }}</span>
                                <component
                                    :is="getSortIcon(`total:${measure.key}`)"
                                    class="h-3 w-3 text-tabula-muted"
                                    aria-hidden="true"
                                />
                            </button>
                        </th>
                    </tr>
                </thead>

                <tbody>
                    <tr v-if="windowRange.topHeight > 0" aria-hidden="true" data-tabula-pivot-spacer="top">
                        <td
                            :colspan="totalTableColCount"
                            :style="{ height: `${windowRange.topHeight}px` }"
                            class="border-0 p-0"
                        />
                    </tr>

                    <tr
                        v-for="rowView in preparedVisibleRows"
                        :key="rowView.entry.node.path"
                        :data-tabula-pivot-row="rowView.entry.node.path"
                        class="group hover:bg-tabula-surface-subtle/50"
                    >
                        <th
                            scope="row"
                            class="sticky start-0 z-10 border-b border-e border-tabula-border bg-tabula-surface py-2 pe-3 text-start text-tabula-text group-hover:bg-tabula-surface-subtle/50"
                            :class="
                                rowView.entry.node.depth === 0 && rowView.entry.hasChildren
                                    ? 'font-semibold'
                                    : 'font-medium'
                            "
                            :style="{ paddingInlineStart: `${0.75 + rowView.entry.node.depth * 1.25}rem` }"
                        >
                            <div class="flex items-center gap-1.5">
                                <button
                                    v-if="rowView.entry.hasChildren"
                                    type="button"
                                    :data-tabula-pivot-toggle="rowView.entry.node.path"
                                    :aria-expanded="!rowView.entry.isCollapsed"
                                    :aria-label="`${rowView.entry.isCollapsed ? 'Expand' : 'Collapse'} ${rowView.displayLabel}`"
                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="toggleRowCollapse(rowView.entry.node)"
                                >
                                    <component
                                        :is="rowView.entry.isCollapsed ? chevronRightIcon : chevronDownIcon"
                                        class="h-3.5 w-3.5"
                                        :class="rowView.entry.isCollapsed ? 'rtl:rotate-180' : ''"
                                        aria-hidden="true"
                                    />
                                </button>
                                <span v-else class="inline-block w-1.5 shrink-0" />
                                <span class="truncate">{{ rowView.displayLabel }}</span>
                                <span class="ms-auto shrink-0 font-mono text-[11px] font-normal tabular-nums text-tabula-muted">
                                    {{ rowView.entry.node.row_count }}
                                </span>
                            </div>
                        </th>

                        <td
                            v-for="cellView in rowView.cells"
                            :key="cellView.key"
                            class="border-b border-e border-tabula-border p-0 text-end font-mono tabular-nums text-tabula-text"
                        >
                            <button
                                v-if="cellView.drillable"
                                type="button"
                                :data-tabula-pivot-cell="cellView.cellDataKey"
                                :aria-label="cellView.drillAriaLabel"
                                :title="
                                    cellView.unconvertibleCount > 0
                                        ? `${drillHintLabel} · ${cellView.unconvertibleTooltip}`
                                        : drillHintLabel
                                "
                                class="flex min-h-9 w-full items-center justify-end gap-1 px-3 py-2 text-end transition-colors hover:bg-tabula-accent/10 hover:text-tabula-accent focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                                @click="onDrillCell(rowView.entry.node, cellView.leaf, cellView.measure.key)"
                            >
                                <span>{{ cellView.formatted }}</span>
                                <component
                                    :is="alertIcon"
                                    v-if="cellView.unconvertibleCount > 0"
                                    class="h-3.5 w-3.5 shrink-0 text-amber-700 dark:text-amber-400"
                                    aria-hidden="true"
                                />
                            </button>
                            <span
                                v-else
                                class="flex min-h-9 items-center justify-end gap-1 px-3 py-2 text-tabula-muted"
                            >
                                <span>{{ cellView.formatted }}</span>
                                <span
                                    v-if="cellView.unconvertibleCount > 0"
                                    :title="cellView.unconvertibleTooltip"
                                    class="inline-flex shrink-0 items-center text-amber-700 dark:text-amber-400"
                                >
                                    <component :is="alertIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                                    <span class="sr-only">{{ cellView.unconvertibleTooltip }}</span>
                                </span>
                            </span>
                        </td>

                        <td
                            v-for="rtot in rowView.rowTotals"
                            :key="rtot.key"
                            :data-tabula-pivot-row-total="rtot.dataKey"
                            class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-3 py-2 text-end font-mono font-semibold tabular-nums text-tabula-text"
                        >
                            {{ rtot.formatted }}
                        </td>
                    </tr>

                    <tr v-if="windowRange.bottomHeight > 0" aria-hidden="true" data-tabula-pivot-spacer="bottom">
                        <td
                            :colspan="totalTableColCount"
                            :style="{ height: `${windowRange.bottomHeight}px` }"
                            class="border-0 p-0"
                        />
                    </tr>
                </tbody>

                <tfoot v-if="showFooterTotals">
                    <tr data-tabula-pivot-footer-totals class="bg-tabula-surface-subtle font-semibold text-tabula-text">
                        <th
                            scope="row"
                            class="sticky start-0 bottom-0 z-30 border-t border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-start font-semibold text-tabula-text"
                        >
                            {{ translate(props.schema, plugin.t, 'pivot.grand_total') }}
                        </th>

                        <td
                            v-for="ctot in preparedFooterColTotals"
                            :key="ctot.key"
                            :data-tabula-pivot-col-total="ctot.dataKey"
                            class="sticky bottom-0 z-20 border-t border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-end font-mono tabular-nums"
                        >
                            {{ ctot.formatted }}
                        </td>

                        <td
                            v-for="gtot in preparedFooterGrandTotals"
                            :key="gtot.key"
                            :data-tabula-pivot-grand-total="gtot.dataKey"
                            class="sticky bottom-0 z-20 border-t border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-end font-mono font-bold tabular-nums"
                        >
                            {{ gtot.formatted }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <span class="sr-only" aria-live="polite" data-tabula-pivot-announcement>
            {{ liveAnnouncement }}
        </span>
    </section>
</template>

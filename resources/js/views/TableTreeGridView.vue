<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onMounted,
    onScopeDispose,
    onUpdated,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import type { Cell, Column, Header } from '@tanstack/vue-table'
import { router } from '@inertiajs/vue3'
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { useTreeGrid, type FlattenedTreeNode, type FlattenedTreeRowNode } from '../composables/useTreeGrid'
import { useVirtualMeasurement } from '../composables/useVirtualMeasurement'
import { formatSummaryItem, isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { getServerTableRuntimeBridge } from '../transports/types'
import { resolveRowDisplayLabel } from '../utils/cellValues'
import { escapeSelectorAttr, isTypingTarget } from '../utils/dom'
import {
    alignmentClass,
    fallbackColumnSchema,
    headerAlignmentFlexClass,
    resolveColumnWidthStyle,
    resolveDensityTokens,
    resolveWrapModeClass,
    type DensityTokens,
} from '../utils/gridLayout'
import {
    computePinnedLayout,
    getLeadingUtilityPinnedClass as buildLeadingUtilityPinnedClass,
    getPinEdgeAttr as resolvePinEdgeAttr,
    getPinnedColumnClass,
    getPinnedColumnOffsetStyle,
    getRowActionsPinnedClass as buildRowActionsPinnedClass,
    resolvePinnedColumnWidthPx,
    type LeadingUtilKey,
    type PinnedLayoutOffsets,
    type PinnedSection,
} from '../utils/gridPinning'
import { normalizeMaxHeight, parseNumericPx, shallowEqualNumberRecords } from '../utils/layout'
import { handleMenuKeydown, handleMenuTriggerKeydown, isEllipsisGroup } from '../utils/menuKeyboard'
import { getFilterSlotNames } from '../utils/slots'
import { CELL_TONE_CLASSES } from '../utils/styles'
import {
    TREE_NODE_MIME,
    createDwellExpander,
    resolveDropPosition,
    validateTreeDrop,
    type TreeDropPosition,
} from '../utils/treeDnd'
import {
    computeTreeCheckboxState,
    hasUnloadedChildrenHint,
    toggleTreeRowSelection,
} from '../utils/treeSelection'
import { sanitizeSafeUrl } from '../utils/url'
import {
    VIRTUAL_ROW_HEIGHT_BY_DENSITY,
    computeScrollTopForRow,
    computeVirtualLayout,
    type VirtualAnchor,
    type VirtualLayout,
} from '../utils/virtualScroll'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    getVisibleRowActions as filterVisibleRowActions,
    getRowCellInvoker,
    handleRowSurfaceClick,
    openRowDetail,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from '../components/rowHelpers'
import type {
    CellSlotProps,
    FilterSlotProps,
    HeaderSlotProps,
    ServerTableFeatures,
    ViewModeComponentProps,
} from '../types/components'
import type {
    ActionSchema,
    ColumnSchema,
    EmptyStateSchema,
    FilterSchema,
    TreeGridViewProps,
} from '../types/schema'
import type {
    RowDetailPayload,
    TableRow,
    TableSummaryItem,
    TreeRollupCellValue,
} from '../types/wire'

const TableExpandableRow = defineAsyncComponent(() => import('@tabula/components/TableExpandableRow.vue'))
const TableFilters = defineAsyncComponent(() => import('@tabula/components/TableFilters.vue'))

const props = defineProps<ViewModeComponentProps<TCells, Partial<TreeGridViewProps>>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    'row-contextmenu': [row: TableRow<TCells>, event: MouseEvent]
}>()

const slots = defineSlots<{
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
    'row-actions'?: (props: {
        row: TableRow<TCells>
        actions: readonly ActionSchema[]
        trigger: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
    }) => unknown
    'row-detail'?: (props: {
        row: TableRow<TCells>
        detail: RowDetailPayload | null
        isLoading: boolean
        error: string | null
        retry: () => Promise<void>
    }) => unknown
    'scroll-footer'?: () => unknown
    [key: `cell-${string}`]: ((props: CellSlotProps<TCells>) => unknown) | undefined
    [key: `header-${string}`]: ((props: HeaderSlotProps<TCells>) => unknown) | undefined
    [key: `summary-${string}`]:
        | ((props: {
              summaries: readonly TableSummaryItem[]
              column: ColumnSchema
          }) => unknown)
        | undefined
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()
const bridge = getServerTableRuntimeBridge<TCells>(props.table)
const tree = useTreeGrid<TCells>(props.table, () => props.viewProps)

const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const alertCircleIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const sortAscIcon = computed(() => resolveIcon('sortAsc', plugin.icons))
const sortDescIcon = computed(() => resolveIcon('sortDesc', plugin.icons))
const sortNeutralIcon = computed(() => resolveIcon('sortNeutral', plugin.icons))
const moreVerticalIcon = computed(() => resolveIcon('moreVertical', plugin.icons))
const moreHorizontalIcon = computed(() => resolveIcon('moreHorizontal', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))

const scrollContainerRef = useTemplateRef<HTMLDivElement>('scrollContainerEl')
const tableRef = useTemplateRef<HTMLTableElement>('tableEl')
const theadRef = useTemplateRef<HTMLTableSectionElement>('theadEl')

const isMinimal = computed(() => isMinimalTheme(props.schema))
const selectionEnabled = computed(
    () => props.schema.capabilities.row_selection || props.schema.selection.enabled,
)
const expandingEnabled = computed(
    () => props.schema.capabilities.row_expanding || props.schema.row_component !== null,
)
const isSlideOverDetail = computed(
    () => props.schema.row_component?.presentation === 'slide_over',
)
const rowActionsEnabled = computed(() => props.schema.row_actions.length > 0)

const headerGroups = computed(() =>
    props.table.table
        .getHeaderGroups()
        .map((group) => ({
            ...group,
            headers: group.headers.filter((header) => header.colSpan > 0),
        }))
        .filter(
            (group) =>
                group.headers.length > 0 &&
                !group.headers.every((header) => header.isPlaceholder),
        ),
)

const visibleLeafColumns = computed(() => [
    ...props.table.table.getStartVisibleLeafColumns(),
    ...props.table.table.getCenterVisibleLeafColumns(),
    ...props.table.table.getEndVisibleLeafColumns(),
])

const visibleColumnSchemas = computed<readonly ColumnSchema[]>(() =>
    visibleLeafColumns.value.map((col) => resolveColumnSchema(col)),
)

const hierarchyColumnKey = computed<string | null>(() => {
    const configured = tree.config.value.hierarchy_column
    if (configured && visibleLeafColumns.value.some((col) => col.id === configured)) {
        return configured
    }
    return visibleLeafColumns.value[0]?.id ?? null
})

const visibleColumnCount = computed(() =>
    Math.max(
        1,
        visibleLeafColumns.value.length +
            (selectionEnabled.value ? 1 : 0) +
            (expandingEnabled.value ? 1 : 0) +
            (rowActionsEnabled.value ? 1 : 0),
    ),
)

const densityTokens = computed<DensityTokens>(() =>
    resolveDensityTokens(props.table.density.value, isMinimal.value),
)
const cellWrapClass = computed(() => resolveWrapModeClass(props.table.wrapMode.value))
const headerBottomBorderClass = computed<string>(() =>
    isMinimal.value ? 'border-b border-tabula-border/50' : 'border-b border-tabula-border',
)

const isVirtualMode = computed<boolean>(
    () =>
        props.schema.virtualization?.enabled === true &&
        props.schema.pagination_mode === 'none',
)

const effectiveMaxHeight = computed<string | null>(
    () =>
        normalizeMaxHeight(
            props.maxHeight !== undefined ? props.maxHeight : props.schema.max_height,
        ) ?? (isVirtualMode.value ? '600px' : null),
)

const containerClientHeight = shallowRef(0)
const virtualScrollTop = shallowRef(0)
let stickyAnchor: VirtualAnchor | null = null

const effectiveViewportHeight = computed<number>(() => {
    if (containerClientHeight.value > 0) {
        return containerClientHeight.value
    }
    return parseNumericPx(effectiveMaxHeight.value) ?? 600
})

const virtualMeasurement = useVirtualMeasurement({
    isActive: () => isVirtualMode.value,
    getTable: () => tableRef.value,
    fallbackEstimate: () => {
        const configured = props.schema.virtualization?.row_height
        if (typeof configured === 'number' && Number.isFinite(configured) && configured > 0) {
            return configured
        }
        return (
            VIRTUAL_ROW_HEIGHT_BY_DENSITY[props.table.density.value] ??
            VIRTUAL_ROW_HEIGHT_BY_DENSITY.comfortable
        )
    },
})

const virtualLayout = computed<VirtualLayout>(() => {
    const _v = virtualMeasurement.version.value
    void _v
    return computeVirtualLayout({
        total: tree.visibleNodes.value.length,
        estimate: virtualMeasurement.estimate.value,
        viewportHeight: effectiveViewportHeight.value,
        scrollTop: virtualScrollTop.value,
        heightOf: virtualMeasurement.heightOf,
        stickyAnchor,
    })
})

watch(
    () => virtualLayout.value.anchor,
    (anchor) => {
        stickyAnchor = anchor
    },
    { flush: 'sync' },
)

watch(
    () => tree.visibleNodes.value.length,
    () => {
        if (isVirtualMode.value) {
            stickyAnchor = null
            virtualMeasurement.invalidate()
        }
    },
    { flush: 'sync' },
)

const renderedNodes = computed<readonly FlattenedTreeNode<TCells>[]>(() => {
    const all = tree.visibleNodes.value
    if (!isVirtualMode.value) {
        return all
    }
    const { renderStart, renderEnd } = virtualLayout.value
    return all.slice(renderStart, renderEnd)
})

function onScrollContainerScroll(): void {
    const el = scrollContainerRef.value
    if (isVirtualMode.value && el) {
        virtualScrollTop.value = el.scrollTop
    }
}

const measuredUtilWidths = shallowRef<Record<string, number>>({})
const measuredColumnWidths = shallowRef<Record<string, number>>({})

function measureElementWidth(el: Element | null | undefined): number {
    if (!(el instanceof HTMLElement)) {
        return 0
    }
    const rectWidth =
        typeof el.getBoundingClientRect === 'function' ? el.getBoundingClientRect().width : 0
    return rectWidth > 0 ? rectWidth : el.offsetWidth
}

function measureLayoutMetrics(): void {
    const containerEl = scrollContainerRef.value
    const theadEl = theadRef.value
    if (containerEl) {
        containerClientHeight.value = containerEl.clientHeight
    }
    if (!theadEl) {
        return
    }
    const nextUtils: Record<string, number> = {}
    for (const el of theadEl.querySelectorAll<HTMLElement>('th[data-tabula-pin-util]')) {
        const key = el.getAttribute('data-tabula-pin-util')
        if (!key) continue
        const w = measureElementWidth(el)
        if (w > 0) {
            nextUtils[key] = w
        }
    }
    const nextCols: Record<string, number> = {}
    for (const el of theadEl.querySelectorAll<HTMLElement>('th[data-tabula-col-header]')) {
        const key = el.getAttribute('data-tabula-col-header')
        if (!key) continue
        const w = measureElementWidth(el)
        if (w > 0) {
            nextCols[key] = w
        }
    }
    if (!shallowEqualNumberRecords(measuredUtilWidths.value, nextUtils)) {
        measuredUtilWidths.value = nextUtils
    }
    if (!shallowEqualNumberRecords(measuredColumnWidths.value, nextCols)) {
        measuredColumnWidths.value = nextCols
    }
}

onMounted(() => {
    measureLayoutMetrics()
    if (isVirtualMode.value) {
        virtualMeasurement.measure()
    }
})

onUpdated(() => {
    if (isVirtualMode.value) {
        virtualMeasurement.measure()
    }
})

function resolveColumnSchema(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): ColumnSchema {
    return column.columnDef.meta?.schema ?? fallbackColumnSchema(column.id)
}

function resolvePinnedColumnWidth(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): number {
    return resolvePinnedColumnWidthPx(column.columnDef.meta?.schema, {
        measuredWidth: measuredColumnWidths.value[column.id],
        sizedWidth: props.table.columnSizing.value[column.id],
        tanstackSize: column.getSize(),
    })
}

const pinnedLayout = computed<PinnedLayoutOffsets>(() =>
    computePinnedLayout({
        startColumns: visibleLeafColumns.value
            .filter((col) => col.getIsPinned() === 'start')
            .map((col) => ({ id: col.id, width: resolvePinnedColumnWidth(col) })),
        endColumns: visibleLeafColumns.value
            .filter((col) => col.getIsPinned() === 'end')
            .map((col) => ({ id: col.id, width: resolvePinnedColumnWidth(col) })),
        isMinimal: isMinimal.value,
        flags: {
            reorder: false,
            rowPinning: false,
            selection: selectionEnabled.value,
            expanding: expandingEnabled.value,
            rowActions: rowActionsEnabled.value,
        },
        utilWidths: measuredUtilWidths.value,
    }),
)

function getPinEdgeAttr(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): 'start' | 'end' | undefined {
    return resolvePinEdgeAttr(column.id, pinnedLayout.value)
}

function getPinnedClass(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
    section: PinnedSection,
): string {
    const pinned = column.getIsPinned()
    const isEdge =
        (pinned === 'start' && column.id === pinnedLayout.value.lastStartPinnedId) ||
        (pinned === 'end' && column.id === pinnedLayout.value.firstEndPinnedId)
    return getPinnedColumnClass(pinned, {
        isEdge,
        section,
        isMinimal: isMinimal.value,
        hasMaxHeight: effectiveMaxHeight.value !== null,
    })
}

function getLeafCellStyle(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Record<string, string> | undefined {
    const widthStyle = resolveColumnWidthStyle(column.columnDef.meta?.schema, {
        sizedWidth: props.table.columnSizing.value[column.id],
    })
    const pinnedStyle = getPinnedColumnOffsetStyle(
        column.getIsPinned(),
        column.id,
        pinnedLayout.value,
    )
    if (!widthStyle && !pinnedStyle) {
        return undefined
    }
    return { ...(widthStyle ?? {}), ...(pinnedStyle ?? {}) }
}

function getLeadingUtilityStyle(key: LeadingUtilKey): Record<string, string> | undefined {
    const offset = pinnedLayout.value.leadingOffsets[key]
    return offset !== undefined ? { insetInlineStart: `${offset}px` } : undefined
}

function getLeadingUtilityPinnedClass(key: LeadingUtilKey, section: PinnedSection): string {
    return buildLeadingUtilityPinnedClass(
        pinnedLayout.value,
        key,
        section,
        isMinimal.value,
        effectiveMaxHeight.value !== null,
    )
}

function getRowActionsStyle(): Record<string, string> | undefined {
    const offset = pinnedLayout.value.rowActionsOffset
    return offset !== null ? { insetInlineEnd: `${offset}px` } : undefined
}

function getRowActionsPinnedClass(section: PinnedSection, isMenuOpen = false): string {
    return buildRowActionsPinnedClass(
        pinnedLayout.value,
        section,
        isMinimal.value,
        effectiveMaxHeight.value !== null,
        isMenuOpen,
    )
}

const showHeaderFiltersRow = computed(
    () =>
        props.schema.filter_layout === 'header_row' &&
        props.schema.filters.length > 0,
)

const filterByColumnKey = computed<Map<string, FilterSchema>>(() => {
    const map = new Map<string, FilterSchema>()
    const leafIds = new Set(visibleLeafColumns.value.map((col) => col.id))
    for (const filter of props.schema.filters) {
        const mappedCol =
            typeof filter.meta['column'] === 'string' && leafIds.has(filter.meta['column'])
                ? filter.meta['column']
                : leafIds.has(filter.key)
                  ? filter.key
                  : null
        if (mappedCol !== null && !map.has(mappedCol)) {
            map.set(mappedCol, filter)
        }
    }
    return map
})

const unmappedHeaderFilters = computed<FilterSchema[]>(() => {
    const matched = new Set<string>()
    for (const filter of filterByColumnKey.value.values()) {
        matched.add(filter.key)
    }
    return props.schema.filters.filter((filter) => !matched.has(filter.key))
})

const hasSummaries = computed(() =>
    visibleLeafColumns.value.some((col) => (props.table.summaries.value[col.id]?.length ?? 0) > 0),
)

function getHeaderSlot(key: string) {
    return slots[`header-${key}`]
}

function getCellSlot(key: string) {
    return slots[`cell-${key}`]
}

function getSummarySlot(key: string) {
    return slots[`summary-${key}`]
}

function getAriaSort(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.getCanSort()) {
        return undefined
    }
    const dir = column.getIsSorted()
    if (dir === 'asc') return 'ascending'
    if (dir === 'desc') return 'descending'
    return 'none'
}

function onHeaderSortClick(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: MouseEvent,
): void {
    props.table.toggleSort(header.column.id, event.shiftKey)
}

function canResizeHeader(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
): boolean {
    if (
        !props.schema.capabilities.column_resizing ||
        header.isPlaceholder ||
        header.subHeaders.length > 0
    ) {
        return false
    }
    return resolveColumnSchema(header.column).resizable !== false
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(props.schema.row_actions, row, { preserveGroups: true })
}

function getFlattenedRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(props.schema.row_actions, row)
}

const rowActionsMenuEnabled = computed(
    () => props.schema.row_actions_menu?.enabled === true,
)

const rowActionsMenuLabel = computed(
    () =>
        props.schema.row_actions_menu?.label ||
        translate(props.schema, plugin.t, 'accessibility.row_actions'),
)

const openRowActionsMenuKey = shallowRef<string | null>(null)
const openRowGroupKey = shallowRef<string | null>(null)

function isRowActionsMenuOpen(rowKey: string): boolean {
    return (
        openRowActionsMenuKey.value === rowKey ||
        (openRowGroupKey.value !== null && openRowGroupKey.value.startsWith(`${rowKey}:`))
    )
}

function closeAllRowActionMenus(): void {
    openRowActionsMenuKey.value = null
    openRowGroupKey.value = null
}

function toggleRowActionsMenu(rowKey: string): void {
    openRowGroupKey.value = null
    openRowActionsMenuKey.value = openRowActionsMenuKey.value === rowKey ? null : rowKey
}

function toggleRowActionGroup(rowKey: string, groupKey: string): void {
    const id = `${rowKey}:${groupKey}`
    openRowActionsMenuKey.value = null
    openRowGroupKey.value = openRowGroupKey.value === id ? null : id
}

async function triggerRowAction(action: ActionSchema, row: TableRow<TCells>): Promise<void> {
    closeAllRowActionMenus()
    await props.triggerRowAction(action, row)
}

useOutsideDismiss(
    () => openRowGroupKey.value !== null || openRowActionsMenuKey.value !== null,
    {
        isInside: (target) =>
            target instanceof Element && target.closest('[data-tabula-row-action-group]') !== null,
        onDismiss: closeAllRowActionMenus,
    },
)

const EMPTY_KEY_SET: ReadonlySet<string> = new Set()
const EMPTY_LOCK_BADGE_MAP: ReadonlyMap<string, string> = new Map()

const lockedByOtherKeys = computed<ReadonlySet<string>>(() => {
    if (props.schema.lock_config?.block_other_editors !== true) {
        return EMPTY_KEY_SET
    }
    const set = new Set<string>()
    for (const row of tree.allLoadedRowsByKey.value.values()) {
        if (props.table.isRowLockedByOther(row)) {
            set.add(row._key)
        }
    }
    return set
})

const visibleLockBadges = computed<ReadonlyMap<string, string>>(() => {
    const rows = Array.from(tree.allLoadedRowsByKey.value.values())
    if (!props.schema.lock_config && !rows.some((r) => Boolean(r._locked_by))) {
        return EMPTY_LOCK_BADGE_MAP
    }
    const map = new Map<string, string>()
    for (const row of rows) {
        if (props.table.activeLockKeys.value.has(row._key)) {
            continue
        }
        const lock = props.table.getRowLock(row._key)
        if (lock) {
            map.set(
                row._key,
                translate(props.schema, plugin.t, 'locks.editing_by', { name: lock.name }),
            )
        }
    }
    return map
})

function isRowExpandedInGrid(rowKey: string): boolean {
    const exp = props.table.expanded.value
    return exp === true || exp[rowKey] === true
}

function isRowDetailOpen(row: TableRow<TCells>): boolean {
    if (isSlideOverDetail.value) {
        return props.table.activeDrawerRowKey.value === row._key
    }
    return isRowExpandedInGrid(row._key)
}

async function onToggleRowDetail(row: TableRow<TCells>): Promise<void> {
    await openRowDetail(props.table, props.schema, row)
}

function onHoverRowDetail(row: TableRow<TCells>): void {
    if (row._expandable !== false) {
        props.table.prefetchRowDetails(row._key)
    }
}

function getRowToneClass(row: TableRow<TCells>): string {
    return row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : ''
}

function getCellToneClass(row: TableRow<TCells>, columnKey: string): string {
    const tone = row._cell_meta?.[columnKey]?.tone
    return tone ? CELL_TONE_CLASSES[tone] ?? '' : ''
}

function getRowCheckboxState(row: TableRow<TCells>) {
    return computeTreeCheckboxState({
        row,
        isRowSelected: props.table.isRowSelected,
        isRowSelectable: props.table.isRowSelectable,
        childrenByParent: tree.childrenByParent.value,
        selectionMode: tree.config.value.selection_mode,
    })
}

function hasUnloadedHint(row: TableRow<TCells>): boolean {
    const loadedCount = tree.childrenByParent.value.get(row._key)?.length ?? 0
    return hasUnloadedChildrenHint(row, loadedCount, tree.config.value.selection_mode)
}

function getSelectionCheckboxTitle(row: TableRow<TCells>): string | undefined {
    const disabledReason = props.table.getRowDisabledReason(row)
    if (disabledReason) {
        return disabledReason
    }
    if (hasUnloadedHint(row)) {
        return translate(props.schema, plugin.t, 'tree.unloaded_children_hint')
    }
    return undefined
}

function onRowCheckboxChange(row: TableRow<TCells>, event: Event): void {
    const checked =
        event.target instanceof HTMLInputElement ? event.target.checked : undefined
    toggleTreeRowSelection({
        row,
        checked,
        selectionMode: tree.config.value.selection_mode,
        isRowSelected: props.table.isRowSelected,
        isRowSelectable: props.table.isRowSelectable,
        childrenByParent: tree.childrenByParent.value,
        toggleRowSelection: props.table.toggleRowSelection,
        setRowsSelection: bridge?.setRowsSelection,
    })
}

function getHeaderCheckboxState(): { checked: boolean; indeterminate: boolean } {
    const loadedRows = Array.from(tree.allLoadedRowsByKey.value.values()).filter((row) =>
        props.table.isRowSelectable(row),
    )
    if (loadedRows.length === 0) {
        return { checked: false, indeterminate: false }
    }
    let selectedCount = 0
    for (const row of loadedRows) {
        if (props.table.isRowSelected(row)) {
            selectedCount++
        }
    }
    return {
        checked: selectedCount === loadedRows.length,
        indeterminate: selectedCount > 0 && selectedCount < loadedRows.length,
    }
}

function onToggleSelectAllLoaded(event: Event): void {
    const targetChecked =
        event.target instanceof HTMLInputElement
            ? event.target.checked
            : !getHeaderCheckboxState().checked
    if (bridge?.setRowsSelection) {
        const selectable = Array.from(tree.allLoadedRowsByKey.value.values()).filter((row) =>
            targetChecked ? props.table.isRowSelectable(row) : true,
        )
        bridge.setRowsSelection(selectable, targetChecked)
        return
    }
    props.table.toggleSelectAllOnPage(targetChecked)
}

const ROLLUP_BADGE_MAP: Record<TreeRollupCellValue['aggregate'], string> = {
    sum: 'Σ',
    count: '#',
    avg: 'avg',
    min: 'min',
    max: 'max',
    custom: 'fx',
}

function isEditableOrInteractiveCell(row: TableRow<TCells>, colSchema: ColumnSchema): boolean {
    if ((row._interactions?.[colSchema.key]?.length ?? 0) > 0) {
        return true
    }
    if (getCellSlot(colSchema.key) !== undefined) {
        return true
    }
    return (
        colSchema.component.name.startsWith('tabula:editable-') ||
        colSchema.component.name === 'tabula:toggle' ||
        colSchema.component.name === 'tabula:select' ||
        colSchema.component.name === 'tabula:checkbox'
    )
}

function resolveRollupInfo(
    node: FlattenedTreeRowNode<TCells>,
    colSchema: ColumnSchema,
): {
    aggregate: TreeRollupCellValue['aggregate']
    badge: string
    formatted: string
    tooltip: string
} | null {
    if (node.isLeaf) {
        return null
    }
    const rollup = node.row._tree?.rollups?.[colSchema.key]
    if (!rollup) {
        return null
    }
    const rollupLabel =
        rollup.label ?? tree.config.value.rollups[colSchema.key]?.label ?? colSchema.label
    const formatted = formatSummaryItem(
        {
            key: rollup.aggregate,
            label: rollupLabel,
            value: rollup.value,
            formatted: rollup.formatted ?? null,
            scope: 'filtered',
        },
        colSchema,
        props.schema,
        plugin.formatters,
    )
    let tooltip = translate(props.schema, plugin.t, 'tree.rollup_tooltip', {
        label: rollupLabel,
        value: formatted,
    })
    if (rollup.scope === 'self_and_descendants') {
        const ownVal = node.row.cells[colSchema.key]
        if (ownVal !== null && ownVal !== undefined && ownVal !== '') {
            const ownFormatted = formatSummaryItem(
                {
                    key: 'value',
                    label: colSchema.label,
                    value: ownVal as number | string,
                    scope: 'page',
                },
                colSchema,
                props.schema,
                plugin.formatters,
            )
            tooltip = translate(props.schema, plugin.t, 'tree.rollup_tooltip_with_own', {
                label: rollupLabel,
                value: formatted,
                own: ownFormatted,
            })
        }
    }
    return {
        aggregate: rollup.aggregate,
        badge: ROLLUP_BADGE_MAP[rollup.aggregate] ?? 'Σ',
        formatted,
        tooltip,
    }
}

function renderSummaryValue(
    item: TableSummaryItem,
    col: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): string {
    return formatSummaryItem(item, resolveColumnSchema(col), props.schema, plugin.formatters)
}

function buildCellProps(row: TableRow<TCells>, colSchema: ColumnSchema) {
    return buildRowCellProps(props.table, row, colSchema)
}

function resolveSlotCell(
    row: TableRow<TCells>,
    col: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Cell<ServerTableFeatures, TableRow<TCells>, unknown> {
    const tableRow =
        props.table.table.getRowModel().rowsById[row._key] ??
        props.table.table.getCoreRowModel().rowsById[row._key]
    const existing = tableRow?.getAllCells().find((c) => c.column.id === col.id)
    if (existing) {
        return existing
    }
    return {
        id: `${row._key}_${col.id}`,
        column: col,
        getValue: () => row.cells[col.id],
        row: { id: row._key, original: row },
    } as unknown as Cell<ServerTableFeatures, TableRow<TCells>, unknown>
}

function canReparentRow(row: TableRow<TCells>): boolean {
    return (
        tree.config.value.can_reparent &&
        row._tree?.can_reparent !== false &&
        !lockedByOtherKeys.value.has(row._key)
    )
}

function canReorderSiblings(row: TableRow<TCells>): boolean {
    return tree.config.value.has_order_column && canReparentRow(row)
}

const draggingRowKey = shallowRef<string | null>(null)
const dropTargetState = shallowRef<{
    rowKey: string
    position: TreeDropPosition
    valid: boolean
} | null>(null)

const dwellExpander = createDwellExpander(600, (parentKey) => {
    void tree.expandNode(parentKey)
})
onScopeDispose(() => {
    dwellExpander.dispose()
})

function extractDraggedRowKey(event: DragEvent): string | null {
    if (draggingRowKey.value !== null) {
        return draggingRowKey.value
    }
    const raw = event.dataTransfer?.getData(TREE_NODE_MIME)
    return raw && raw !== '' ? raw : null
}

function isTreeDragEvent(event: DragEvent): boolean {
    if (draggingRowKey.value !== null) {
        return true
    }
    const types = event.dataTransfer?.types
    if (types && Array.from(types).includes(TREE_NODE_MIME)) {
        return true
    }
    const raw = event.dataTransfer?.getData(TREE_NODE_MIME)
    return Boolean(raw && raw !== '')
}

function onRowDragStart(row: TableRow<TCells>, event: DragEvent): void {
    if (!canReparentRow(row)) {
        event.preventDefault()
        return
    }
    draggingRowKey.value = row._key
    dropTargetState.value = null
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData(TREE_NODE_MIME, row._key)
    }
}

function onRowDragEnd(): void {
    draggingRowKey.value = null
    dropTargetState.value = null
    dwellExpander.cancel()
}

function onRowDragOver(node: FlattenedTreeRowNode<TCells>, event: DragEvent): void {
    if (!tree.config.value.can_reparent || !isTreeDragEvent(event)) {
        return
    }
    const sourceKey = extractDraggedRowKey(event)
    if (!sourceKey) {
        return
    }
    const rect =
        event.currentTarget instanceof HTMLElement
            ? event.currentTarget.getBoundingClientRect()
            : { top: 0, height: 0 }
    const position = resolveDropPosition({
        clientY: event.clientY,
        rowRect: rect,
        hasOrderColumn: tree.config.value.has_order_column,
    })
    const validation = validateTreeDrop({
        sourceKey,
        targetKey: node.key,
        position,
        rowsByKey: tree.allLoadedRowsByKey.value,
        childrenByParent: tree.childrenByParent.value,
        maxDepth: tree.config.value.max_depth,
        allowRootDrop: tree.config.value.allow_root_drop,
        canReparent: tree.config.value.can_reparent,
    })
    dropTargetState.value = { rowKey: node.key, position, valid: validation.valid }

    if (validation.valid) {
        event.preventDefault()
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move'
        }
    }

    if (
        position === 'inside' &&
        node.hasChildren &&
        !node.isExpanded &&
        !node.depthCapped &&
        validation.valid
    ) {
        dwellExpander.schedule(node.key)
    } else {
        dwellExpander.cancel()
    }
}

function onRowDragLeave(node: FlattenedTreeRowNode<TCells>, event: DragEvent): void {
    const current = event.currentTarget
    const related = event.relatedTarget
    if (current instanceof Node && related instanceof Node && current.contains(related)) {
        return
    }
    if (dropTargetState.value?.rowKey === node.key) {
        dropTargetState.value = null
    }
    dwellExpander.cancel()
}

async function onRowDrop(node: FlattenedTreeRowNode<TCells>, event: DragEvent): Promise<void> {
    if (!tree.config.value.can_reparent || !isTreeDragEvent(event)) {
        return
    }
    event.preventDefault()
    dwellExpander.cancel()

    const sourceKey = extractDraggedRowKey(event)
    draggingRowKey.value = null
    dropTargetState.value = null
    if (!sourceKey) {
        return
    }

    const rect =
        event.currentTarget instanceof HTMLElement
            ? event.currentTarget.getBoundingClientRect()
            : { top: 0, height: 0 }
    const position = resolveDropPosition({
        clientY: event.clientY,
        rowRect: rect,
        hasOrderColumn: tree.config.value.has_order_column,
    })
    const validation = validateTreeDrop({
        sourceKey,
        targetKey: node.key,
        position,
        rowsByKey: tree.allLoadedRowsByKey.value,
        childrenByParent: tree.childrenByParent.value,
        maxDepth: tree.config.value.max_depth,
        allowRootDrop: tree.config.value.allow_root_drop,
        canReparent: tree.config.value.can_reparent,
    })
    if (!validation.valid) {
        return
    }

    const siblingKey = position === 'before' || position === 'after' ? node.key : null
    await tree.reparentRow(sourceKey, validation.targetParentKey, position, siblingKey)
}

function onRootDragOver(event: DragEvent): void {
    if (!tree.config.value.can_reparent || !tree.config.value.allow_root_drop || !isTreeDragEvent(event)) {
        return
    }
    const sourceKey = extractDraggedRowKey(event)
    if (!sourceKey) {
        return
    }
    const validation = validateTreeDrop({
        sourceKey,
        targetKey: null,
        position: 'inside',
        rowsByKey: tree.allLoadedRowsByKey.value,
        childrenByParent: tree.childrenByParent.value,
        maxDepth: tree.config.value.max_depth,
        allowRootDrop: tree.config.value.allow_root_drop,
        canReparent: tree.config.value.can_reparent,
    })
    dropTargetState.value = { rowKey: '__root__', position: 'inside', valid: validation.valid }
    if (validation.valid) {
        event.preventDefault()
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move'
        }
    }
}

async function onRootDrop(event: DragEvent): Promise<void> {
    if (!tree.config.value.can_reparent || !tree.config.value.allow_root_drop || !isTreeDragEvent(event)) {
        return
    }
    event.preventDefault()
    dwellExpander.cancel()
    const sourceKey = extractDraggedRowKey(event)
    draggingRowKey.value = null
    dropTargetState.value = null
    if (!sourceKey) {
        return
    }
    const validation = validateTreeDrop({
        sourceKey,
        targetKey: null,
        position: 'inside',
        rowsByKey: tree.allLoadedRowsByKey.value,
        childrenByParent: tree.childrenByParent.value,
        maxDepth: tree.config.value.max_depth,
        allowRootDrop: tree.config.value.allow_root_drop,
        canReparent: tree.config.value.can_reparent,
    })
    if (!validation.valid) {
        return
    }
    await tree.reparentRow(sourceKey, null, 'inside', null)
}

// Accessible keyboard/menu reparent fallback (WCAG 2.5.7)
const moveDialogRowKey = shallowRef<string | null>(null)
const moveTargetParentKey = shallowRef<string>('__root__')
const moveDialogRef = useTemplateRef<HTMLElement>('moveDialogEl')
const moveDialogTitleId = useId()
const moveDialogSelectId = useId()

useDialogFocusTrap(
    () => moveDialogRowKey.value !== null,
    moveDialogRef,
    closeMoveDialog,
)

watch(
    () => moveDialogRowKey.value !== null,
    (open) => {
        props.table.registerActiveOverlay('tree-move-dialog', open)
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('tree-move-dialog', false)
})

const moveCandidateTargets = computed(() => {
    const sourceKey = moveDialogRowKey.value
    if (!sourceKey) {
        return [] as Array<{ key: string; label: string; depth: number }>
    }
    const options: Array<{ key: string; label: string; depth: number }> = []
    if (tree.config.value.allow_root_drop) {
        const rootValid = validateTreeDrop({
            sourceKey,
            targetKey: null,
            position: 'inside',
            rowsByKey: tree.allLoadedRowsByKey.value,
            childrenByParent: tree.childrenByParent.value,
            maxDepth: tree.config.value.max_depth,
            allowRootDrop: tree.config.value.allow_root_drop,
            canReparent: tree.config.value.can_reparent,
        })
        if (rootValid.valid) {
            options.push({
                key: '__root__',
                label: translate(props.schema, plugin.t, 'tree.move_to_root'),
                depth: 0,
            })
        }
    }
    const hCol = hierarchyColumnKey.value
    for (const [key, candidate] of tree.allLoadedRowsByKey.value.entries()) {
        if (key === sourceKey) {
            continue
        }
        const check = validateTreeDrop({
            sourceKey,
            targetKey: key,
            position: 'inside',
            rowsByKey: tree.allLoadedRowsByKey.value,
            childrenByParent: tree.childrenByParent.value,
            maxDepth: tree.config.value.max_depth,
            allowRootDrop: tree.config.value.allow_root_drop,
            canReparent: tree.config.value.can_reparent,
        })
        if (check.valid) {
            const labelVal = hCol ? candidate.cells[hCol] : key
            options.push({
                key,
                label: labelVal !== null && labelVal !== undefined ? String(labelVal) : key,
                depth: candidate._tree?.depth ?? 0,
            })
        }
    }
    return options
})

function openMoveDialog(row: TableRow<TCells>): void {
    closeAllRowActionMenus()
    moveDialogRowKey.value = row._key
    const first = moveCandidateTargets.value[0]
    moveTargetParentKey.value = first?.key ?? '__root__'
}

function closeMoveDialog(): void {
    moveDialogRowKey.value = null
}

async function confirmMoveDialog(): Promise<void> {
    const sourceKey = moveDialogRowKey.value
    if (!sourceKey) {
        return
    }
    const selected = moveTargetParentKey.value
    const targetParentKey = selected === '__root__' ? null : selected
    closeMoveDialog()
    await tree.reparentRow(sourceKey, targetParentKey, 'inside', null)
}

async function moveRowSibling(
    node: FlattenedTreeRowNode<TCells>,
    direction: 'up' | 'down',
): Promise<boolean> {
    if (!canReparentRow(node.row) || !tree.config.value.has_order_column) {
        return false
    }
    const siblings = tree.visibleNodes.value.filter(
        (item): item is FlattenedTreeRowNode<TCells> =>
            item.kind === 'row' && item.parentKey === node.parentKey,
    )
    const idx = siblings.findIndex((s) => s.key === node.key)
    const target = direction === 'up' ? siblings[idx - 1] : siblings[idx + 1]
    if (!target) {
        return false
    }
    return await tree.reparentRow(
        node.key,
        node.parentKey,
        direction === 'up' ? 'before' : 'after',
        target.key,
    )
}

const visibleRowNodes = computed<readonly FlattenedTreeRowNode<TCells>[]>(() =>
    tree.visibleNodes.value.filter(
        (node): node is FlattenedTreeRowNode<TCells> => node.kind === 'row',
    ),
)

function focusRowElement(rowKey: string): void {
    props.table.setFocusedRow(rowKey)
    if (typeof document === 'undefined' || !tableRef.value) {
        return
    }
    if (isVirtualMode.value) {
        const targetIndex = tree.visibleNodes.value.findIndex(
            (node) => node.kind === 'row' && node.key === rowKey,
        )
        if (targetIndex >= 0) {
            const layout = virtualLayout.value
            if (targetIndex < layout.visibleStart || targetIndex >= layout.visibleEnd) {
                const nextTop = computeScrollTopForRow({
                    index: targetIndex,
                    total: tree.visibleNodes.value.length,
                    rowHeight: virtualMeasurement.estimate.value,
                    viewportHeight: effectiveViewportHeight.value,
                })
                stickyAnchor = null
                virtualScrollTop.value = nextTop
                if (scrollContainerRef.value) {
                    scrollContainerRef.value.scrollTop = nextTop
                }
            }
        }
    }
    void nextTick(() => {
        const el = tableRef.value?.querySelector<HTMLElement>(
            `tr[data-tabula-tree-row="${escapeSelectorAttr(rowKey)}"]`,
        )
        if (!el || document.activeElement === el) {
            return
        }
        const active = document.activeElement
        const tableRoot =
            tableRef.value?.closest('[data-tabula-table]') ?? scrollContainerRef.value
        const canMoveFocus =
            active === null ||
            active === document.body ||
            tableRef.value?.contains(active) === true ||
            tableRoot?.contains(active) === true
        if (canMoveFocus) {
            el.focus()
        }
    })
}

function handleTreeGridKeydown(event: KeyboardEvent): boolean {
    if (event.defaultPrevented) {
        return false
    }
    if (!props.schema.capabilities.keyboard_navigation) {
        return false
    }
    if (isTypingTarget(event.target)) {
        return false
    }

    if (event.key === 'Escape') {
        if (moveDialogRowKey.value !== null) {
            event.preventDefault()
            closeMoveDialog()
            return true
        }
        if (draggingRowKey.value !== null) {
            event.preventDefault()
            onRowDragEnd()
            return true
        }
        return false
    }

    if (
        props.table.pendingActionDialog.value !== null ||
        props.table.managedModal.value !== null ||
        props.table.pendingInteractionConfirm.value !== null ||
        props.table.activeDrawerRowKey.value !== null ||
        moveDialogRowKey.value !== null
    ) {
        return false
    }

    const targetEl = event.target instanceof Element ? event.target : null
    const isInsideInteractive =
        targetEl !== null &&
        targetEl.closest(
            'button, a, summary, [role="button"], [role="tab"], [role="menuitem"], [role="option"], [role="switch"], [role="checkbox"], [role="combobox"], [role="listbox"], [role="menu"]',
        ) !== null
    const isInsideHeaderOrMenu =
        targetEl !== null &&
        targetEl.closest('thead, [role="menu"], [role="listbox"]') !== null

    if (isInsideInteractive || isInsideHeaderOrMenu) {
        return false
    }

    const nodes = visibleRowNodes.value
    if (nodes.length === 0) {
        return false
    }

    const currentKey = props.table.focusedRowKey.value
    const currentIndex = currentKey !== null ? nodes.findIndex((n) => n.key === currentKey) : -1
    const focusedNode = currentIndex >= 0 ? nodes[currentIndex] : undefined

    if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
        if (focusedNode && canReparentRow(focusedNode.row) && tree.config.value.has_order_column) {
            event.preventDefault()
            void moveRowSibling(focusedNode, event.key === 'ArrowUp' ? 'up' : 'down')
            return true
        }
        return false
    }

    if (event.key === 'ArrowDown' || event.key === 'j') {
        event.preventDefault()
        const nextIdx = currentIndex < nodes.length - 1 ? currentIndex + 1 : 0
        const nextNode = nodes[nextIdx]
        if (nextNode) {
            focusRowElement(nextNode.key)
        }
        return true
    }

    if (event.key === 'ArrowUp' || event.key === 'k') {
        event.preventDefault()
        const prevIdx = currentIndex > 0 ? currentIndex - 1 : nodes.length - 1
        const prevNode = nodes[prevIdx]
        if (prevNode) {
            focusRowElement(prevNode.key)
        }
        return true
    }

    if (event.key === 'Home') {
        event.preventDefault()
        const first = nodes[0]
        if (first) {
            focusRowElement(first.key)
        }
        return true
    }

    if (event.key === 'End') {
        event.preventDefault()
        const last = nodes[nodes.length - 1]
        if (last) {
            focusRowElement(last.key)
        }
        return true
    }

    if (!focusedNode) {
        return false
    }

    if (event.key === '*') {
        event.preventDefault()
        void tree.expandSiblings(focusedNode.key)
        return true
    }

    const isRtl = props.schema.dir === 'rtl'
    const forwardKey = isRtl ? 'ArrowLeft' : 'ArrowRight'
    const backwardKey = isRtl ? 'ArrowRight' : 'ArrowLeft'

    if (event.key === forwardKey) {
        event.preventDefault()
        if (focusedNode.hasChildren && !focusedNode.isExpanded && !focusedNode.depthCapped) {
            void tree.expandNode(focusedNode.key)
            return true
        }
        if (focusedNode.hasChildren && focusedNode.isExpanded) {
            const firstChild = nodes[currentIndex + 1]
            if (firstChild && firstChild.parentKey === focusedNode.key) {
                focusRowElement(firstChild.key)
            }
        }
        return true
    }

    if (event.key === backwardKey) {
        event.preventDefault()
        if (focusedNode.hasChildren && focusedNode.isExpanded) {
            tree.collapseNode(focusedNode.key)
            return true
        }
        if (focusedNode.parentKey !== null) {
            const parent = nodes.find((n) => n.key === focusedNode.parentKey)
            if (parent) {
                focusRowElement(parent.key)
            }
        }
        return true
    }

    if (event.key === ' ' || event.key === 'x') {
        if (selectionEnabled.value) {
            event.preventDefault()
            toggleTreeRowSelection({
                row: focusedNode.row,
                selectionMode: tree.config.value.selection_mode,
                isRowSelected: props.table.isRowSelected,
                isRowSelectable: props.table.isRowSelectable,
                childrenByParent: tree.childrenByParent.value,
                toggleRowSelection: props.table.toggleRowSelection,
                setRowsSelection: bridge?.setRowsSelection,
            })
        }
        return true
    }

    if (event.key === 'Enter') {
        event.preventDefault()
        if (expandingEnabled.value && focusedNode.row._expandable !== false) {
            void openRowDetail(props.table, props.schema, focusedNode.row)
            return true
        }
        const safeUrl = sanitizeSafeUrl(focusedNode.row._url)
        if (safeUrl) {
            if (props.schema.transport === 'inertia' && typeof router?.visit === 'function') {
                router.visit(safeUrl)
            } else if (typeof window !== 'undefined') {
                window.location.assign(safeUrl)
            }
        }
        return true
    }

    return false
}

function onTableKeydown(event: KeyboardEvent): void {
    handleTreeGridKeydown(event)
}

if (bridge) {
    const unregisterKeydown = bridge.registerKeydownDelegate(handleTreeGridKeydown)
    onScopeDispose(unregisterKeydown)
}

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    handleRowSurfaceClick({
        row,
        event,
        table: props.table,
        schema: props.schema,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
    })
}

function onRowContextMenu(row: TableRow<TCells>, event: MouseEvent): void {
    if (!props.schema.capabilities.context_menu || event.shiftKey) {
        return
    }
    if (
        event.target instanceof Element &&
        event.target.closest('input, textarea, select, a, [contenteditable="true"]') !== null
    ) {
        return
    }
    event.preventDefault()
    emit('row-contextmenu', row, event)
}
</script>

<template>
    <div
        ref="scrollContainerEl"
        data-tabula-view="tree"
        data-tabula-scroll-container
        :data-tabula-max-height="effectiveMaxHeight ?? undefined"
        :tabindex="effectiveMaxHeight ? 0 : undefined"
        :role="effectiveMaxHeight ? 'region' : undefined"
        :aria-label="
            effectiveMaxHeight
                ? translate(schema, plugin.t, 'accessibility.table_label')
                : undefined
        "
        :class="[
            effectiveMaxHeight
                ? 'overflow-auto focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent'
                : 'overflow-x-auto',
            ui?.tableWrapper,
        ]"
        :style="
            effectiveMaxHeight
                ? {
                      maxHeight: effectiveMaxHeight,
                      overflowY: 'auto',
                      ...(isVirtualMode ? { overflowAnchor: 'none' } : {}),
                  }
                : undefined
        "
        @scroll="onScrollContainerScroll"
    >
        <div
            v-if="tree.reparentError.value !== null"
            role="alert"
            data-tabula-tree-reparent-error
            class="flex items-center justify-between gap-2 border-b border-rose-200 bg-rose-50 px-4 py-2 text-xs text-tabula-danger dark:border-rose-900/60 dark:bg-rose-950/40"
        >
            <div class="flex items-center gap-2">
                <component :is="alertCircleIcon" class="h-4 w-4 shrink-0" />
                <span>{{ tree.reparentError.value }}</span>
            </div>
            <button
                type="button"
                class="rounded px-2 py-0.5 font-medium hover:bg-rose-100 dark:hover:bg-rose-900/50"
                @click="tree.clearReparentError()"
            >
                {{ translate(schema, plugin.t, 'actions.close') }}
            </button>
        </div>

        <div
            v-if="meta.tree?.truncated"
            data-tabula-tree-truncated
            class="border-b border-amber-200 bg-amber-50/70 px-4 py-1.5 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200"
        >
            {{
                translate(schema, plugin.t, 'tree.truncated_notice', {
                    count: meta.tree.total_nodes ?? rows.length,
                })
            }}
        </div>

        <table
            ref="tableEl"
            role="treegrid"
            data-tabula-tree-grid
            :aria-label="translate(schema, plugin.t, 'accessibility.table_label')"
            :aria-rowcount="
                tree.visibleNodes.value.length > 0 ? tree.visibleNodes.value.length : undefined
            "
            class="w-full border-separate border-spacing-0 text-start text-sm text-tabula-text"
            :class="ui?.table"
            @keydown="onTableKeydown"
        >
            <thead
                ref="theadEl"
                :class="[
                    isMinimal
                        ? [
                              'text-[11px] font-semibold uppercase tracking-wide text-tabula-muted',
                              effectiveMaxHeight ? 'bg-tabula-surface' : 'bg-transparent',
                          ]
                        : 'bg-tabula-surface-subtle text-xs font-semibold uppercase tracking-wide text-tabula-muted',
                    effectiveMaxHeight ? 'sticky top-0 z-20' : '',
                    ui?.thead,
                ]"
            >
                <tr
                    v-for="(headerGroup, groupIndex) in headerGroups"
                    :key="headerGroup.id"
                    role="row"
                >
                    <th
                        v-if="selectionEnabled && groupIndex === 0"
                        scope="col"
                        role="columnheader"
                        data-tabula-pin-util="selection"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="getLeadingUtilityStyle('selection')"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-8' : 'w-10',
                            densityTokens.selectionHeaderPadding,
                            headerBottomBorderClass,
                            getLeadingUtilityPinnedClass('selection', 'thead'),
                            ui?.th,
                        ]"
                    >
                        <input
                            type="checkbox"
                            :checked="getHeaderCheckboxState().checked"
                            :indeterminate="getHeaderCheckboxState().indeterminate"
                            :aria-label="
                                translate(schema, plugin.t, 'accessibility.select_all_rows')
                            "
                            data-tabula-select-all-page
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            @change="onToggleSelectAllLoaded($event)"
                        />
                    </th>

                    <th
                        v-if="expandingEnabled && groupIndex === 0"
                        scope="col"
                        role="columnheader"
                        data-tabula-pin-util="expanding"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="getLeadingUtilityStyle('expanding')"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-8' : 'w-10',
                            densityTokens.utilityHeaderPadding,
                            headerBottomBorderClass,
                            getLeadingUtilityPinnedClass('expanding', 'thead'),
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">Details</span>
                    </th>

                    <th
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        scope="col"
                        role="columnheader"
                        :colspan="header.colSpan > 1 ? header.colSpan : undefined"
                        :aria-sort="getAriaSort(header.column)"
                        :data-tabula-col-header="
                            !header.isPlaceholder && header.subHeaders.length === 0
                                ? header.column.id
                                : undefined
                        "
                        :data-tabula-pin-edge="
                            header.subHeaders.length === 0 || (header.isPlaceholder && header.colSpan === 1)
                                ? getPinEdgeAttr(header.column)
                                : undefined
                        "
                        :style="getLeafCellStyle(header.column)"
                        class="whitespace-nowrap font-semibold"
                        :class="[
                            densityTokens.headerPadding,
                            canResizeHeader(header) ? densityTokens.resizableHeaderEndPadding : '',
                            alignmentClass(header.column.columnDef.meta?.align),
                            header.subHeaders.length === 0 || (header.isPlaceholder && header.colSpan === 1)
                                ? getPinnedClass(header.column, 'thead') || 'relative'
                                : 'relative',
                            header.column.columnDef.meta?.group ||
                            groupIndex === headerGroups.length - 1
                                ? headerBottomBorderClass
                                : '',
                            ui?.th,
                        ]"
                    >
                        <template v-if="!header.isPlaceholder">
                            <span
                                v-if="header.column.columnDef.meta?.group"
                                class="inline-flex items-center gap-1 text-xs font-bold text-tabula-text"
                            >
                                {{ header.column.columnDef.meta.group.label }}
                            </span>
                            <div
                                v-else
                                class="flex items-center gap-1"
                                :class="headerAlignmentFlexClass(header.column.columnDef.meta?.align)"
                            >
                                <slot
                                    v-if="getHeaderSlot(header.column.id)"
                                    :name="`header-${header.column.id}`"
                                    :header="header"
                                    :column="resolveColumnSchema(header.column)"
                                    :table="table"
                                />
                                <button
                                    v-else-if="header.column.getCanSort()"
                                    type="button"
                                    class="-ms-1 inline-flex items-center gap-1.5 rounded px-1 text-tabula-text transition-colors hover:text-tabula-accent"
                                    :class="densityTokens.sortButtonHeight"
                                    @click="onHeaderSortClick(header, $event)"
                                >
                                    <span>{{ resolveColumnSchema(header.column).label }}</span>
                                    <component
                                        :is="
                                            header.column.getIsSorted() === 'asc'
                                                ? sortAscIcon
                                                : header.column.getIsSorted() === 'desc'
                                                  ? sortDescIcon
                                                  : sortNeutralIcon
                                        "
                                        class="h-3.5 w-3.5"
                                        :class="
                                            header.column.getIsSorted()
                                                ? 'text-tabula-accent'
                                                : 'text-tabula-muted/60'
                                        "
                                    />
                                </button>
                                <span v-else class="inline-flex items-center gap-1">
                                    {{ resolveColumnSchema(header.column).label }}
                                </span>
                            </div>
                        </template>
                    </th>

                    <th
                        v-if="rowActionsEnabled && groupIndex === 0"
                        scope="col"
                        role="columnheader"
                        data-tabula-pin-util="rowActions"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="getRowActionsStyle()"
                        class="whitespace-nowrap text-end align-middle font-semibold"
                        :class="[
                            densityTokens.headerPadding,
                            headerBottomBorderClass,
                            getRowActionsPinnedClass('thead'),
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">
                            {{ translate(schema, plugin.t, 'accessibility.row_actions') }}
                        </span>
                    </th>
                </tr>

                <tr
                    v-if="showHeaderFiltersRow"
                    role="row"
                    data-tabula-filter-header-row
                    class="bg-tabula-surface normal-case tracking-normal"
                >
                    <th
                        v-if="selectionEnabled"
                        role="columnheader"
                        :style="getLeadingUtilityStyle('selection')"
                        :class="[
                            densityTokens.selectionHeaderFilterPadding,
                            headerBottomBorderClass,
                            getLeadingUtilityPinnedClass('selection', 'thead-filter'),
                        ]"
                    />
                    <th
                        v-if="expandingEnabled"
                        role="columnheader"
                        :style="getLeadingUtilityStyle('expanding')"
                        :class="[
                            densityTokens.utilityHeaderFilterPadding,
                            headerBottomBorderClass,
                            getLeadingUtilityPinnedClass('expanding', 'thead-filter'),
                        ]"
                    />
                    <th
                        v-for="col in visibleLeafColumns"
                        :key="`hf-${col.id}`"
                        role="columnheader"
                        :style="getLeafCellStyle(col)"
                        :class="[
                            densityTokens.headerFilterPadding,
                            headerBottomBorderClass,
                            getPinnedClass(col, 'thead-filter'),
                        ]"
                    >
                        <TableFilters
                            v-if="filterByColumnKey.has(col.id)"
                            layout="header_cell"
                            :filters="[filterByColumnKey.get(col.id)!]"
                            :values="table.queryState.value.filters"
                            :schema="schema"
                            :ui="ui"
                            :fetch-options="table.fetchFilterOptions"
                            :options-cache="table.filterOptionsCache.value"
                            :loading-options="table.loadingFilterOptions.value"
                            :options-has-more="table.filterOptionsHasMore.value"
                            :options-error="table.filterOptionsError.value"
                            @update:filter="(key, val) => table.setFilter(key, val)"
                        >
                            <template
                                v-for="slotName in getFilterSlotNames(slots)"
                                #[slotName]="slotProps"
                            >
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </th>
                    <th
                        v-if="rowActionsEnabled"
                        role="columnheader"
                        :style="getRowActionsStyle()"
                        :class="[
                            densityTokens.headerFilterPadding,
                            headerBottomBorderClass,
                            getRowActionsPinnedClass('thead-filter'),
                        ]"
                    />
                </tr>

                <tr
                    v-if="showHeaderFiltersRow && unmappedHeaderFilters.length > 0"
                    role="row"
                    data-tabula-unmapped-header-filters
                    class="bg-tabula-surface normal-case tracking-normal"
                >
                    <th
                        role="columnheader"
                        :colspan="visibleColumnCount"
                        :class="[densityTokens.unmappedHeaderFilterPadding, headerBottomBorderClass]"
                    >
                        <TableFilters
                            layout="header_row"
                            :filters="unmappedHeaderFilters"
                            :values="table.queryState.value.filters"
                            :schema="schema"
                            :ui="ui"
                            :fetch-options="table.fetchFilterOptions"
                            :options-cache="table.filterOptionsCache.value"
                            :loading-options="table.loadingFilterOptions.value"
                            :options-has-more="table.filterOptionsHasMore.value"
                            :options-error="table.filterOptionsError.value"
                            @update:filter="(key, val) => table.setFilter(key, val)"
                        />
                    </th>
                </tr>
            </thead>

            <tbody
                class="divide-y divide-tabula-border bg-tabula-surface"
                :class="ui?.tbody"
            >
                <tr
                    v-if="
                        tree.config.value.can_reparent &&
                        tree.config.value.allow_root_drop &&
                        draggingRowKey !== null
                    "
                    role="row"
                    data-tabula-tree-root-dropzone
                    :data-tabula-tree-drop-invalid="
                        dropTargetState?.rowKey === '__root__' && !dropTargetState.valid
                            ? 'true'
                            : undefined
                    "
                    class="bg-tabula-accent/5 text-xs font-medium text-tabula-accent transition-colors"
                    :class="
                        dropTargetState?.rowKey === '__root__' && dropTargetState.valid
                            ? 'bg-tabula-accent/15 ring-2 ring-inset ring-tabula-accent'
                            : ''
                    "
                    @dragover="onRootDragOver"
                    @drop="onRootDrop"
                >
                    <td :colspan="visibleColumnCount" role="gridcell" class="px-4 py-2 text-center">
                        {{ translate(schema, plugin.t, 'tree.root_dropzone') }}
                    </td>
                </tr>

                <tr v-if="tree.visibleNodes.value.length === 0" role="row">
                    <td
                        :colspan="visibleColumnCount"
                        role="gridcell"
                        class="px-6 py-12 text-center"
                        data-tabula-empty
                    >
                        <TableEmptyState
                            :schema="schema"
                            :has-active-filters="table.hasActiveFilters.value"
                            :empty-state="schema.empty_state"
                            :on-clear-filters="table.clearAllFilters"
                            :show-icon="true"
                            :show-actions="true"
                        >
                            <template v-if="slots.empty" #empty="slotProps">
                                <slot name="empty" v-bind="slotProps" />
                            </template>
                        </TableEmptyState>
                    </td>
                </tr>

                <template v-else>
                    <tr
                        v-if="isVirtualMode && virtualLayout.topSpacerHeight > 0"
                        aria-hidden="true"
                        data-tabula-virtual-spacer="top"
                    >
                        <td
                            :colspan="visibleColumnCount"
                            :style="{
                                height: `${virtualLayout.topSpacerHeight}px`,
                                padding: 0,
                                border: 0,
                            }"
                        />
                    </tr>

                    <template
                        v-for="(node, localIdx) in renderedNodes"
                        :key="node.key"
                    >
                        <template v-if="node.kind === 'row'">
                            <tr
                                role="row"
                                :tabindex="
                                    table.focusedRowKey.value === node.key ||
                                    (table.focusedRowKey.value === null &&
                                        localIdx === 0 &&
                                        (!isVirtualMode || virtualLayout.renderStart === 0))
                                        ? 0
                                        : -1
                                "
                                :aria-level="node.depth + 1"
                                :aria-posinset="node.posInSet"
                                :aria-setsize="node.setSize"
                                :aria-expanded="node.hasChildren ? node.isExpanded : undefined"
                                :aria-selected="
                                    selectionEnabled ? table.isRowSelected(node.row) : undefined
                                "
                                :data-tabula-row="node.key"
                                :data-tabula-tree-row="node.key"
                                :data-tabula-tree-depth="node.depth"
                                :data-tabula-tree-leaf="node.isLeaf ? 'true' : 'false'"
                                :data-tabula-tree-expanded="
                                    node.hasChildren ? (node.isExpanded ? 'true' : 'false') : undefined
                                "
                                :data-tabula-tree-matched="node.isMatched ? 'true' : undefined"
                                :data-tabula-tree-ancestor-context="
                                    node.isAncestorContext ? 'true' : undefined
                                "
                                :data-tabula-tree-reparenting="
                                    tree.reparentingKeys.value.has(node.key) ? 'true' : undefined
                                "
                                :data-tabula-row-locked="
                                    lockedByOtherKeys.has(node.key) ? 'true' : undefined
                                "
                                :data-tabula-tree-drop-target="
                                    dropTargetState?.rowKey === node.key ? node.key : undefined
                                "
                                :data-tabula-tree-drop-position="
                                    dropTargetState?.rowKey === node.key
                                        ? dropTargetState.position
                                        : undefined
                                "
                                :data-tabula-tree-drop-invalid="
                                    dropTargetState?.rowKey === node.key && !dropTargetState.valid
                                        ? 'true'
                                        : undefined
                                "
                                :data-tabula-virtual-index="
                                    isVirtualMode ? virtualLayout.renderStart + localIdx : undefined
                                "
                                class="transition-colors hover:bg-tabula-surface-subtle/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                                :class="[
                                    getRowToneClass(node.row),
                                    node.row._url ? 'cursor-pointer' : '',
                                    node.isAncestorContext
                                        ? 'bg-tabula-surface-subtle/25 text-tabula-muted/85'
                                        : '',
                                    node.isMatched ? 'font-medium' : '',
                                    table.focusedRowKey.value === node.key
                                        ? 'bg-tabula-accent/5 ring-1 ring-inset ring-tabula-accent/40'
                                        : '',
                                    dropTargetState?.rowKey === node.key &&
                                    dropTargetState.valid &&
                                    dropTargetState.position === 'inside'
                                        ? 'bg-tabula-accent/10 ring-2 ring-inset ring-tabula-accent'
                                        : '',
                                    dropTargetState?.rowKey === node.key &&
                                    dropTargetState.valid &&
                                    dropTargetState.position === 'before'
                                        ? 'border-t-2 border-t-tabula-accent'
                                        : '',
                                    dropTargetState?.rowKey === node.key &&
                                    dropTargetState.valid &&
                                    dropTargetState.position === 'after'
                                        ? 'border-b-2 border-b-tabula-accent'
                                        : '',
                                    dropTargetState?.rowKey === node.key && !dropTargetState.valid
                                        ? 'bg-rose-50/70 ring-1 ring-inset ring-rose-400 dark:bg-rose-950/30'
                                        : '',
                                    tree.reparentingKeys.value.has(node.key) ? 'opacity-60' : '',
                                    ui?.tr,
                                ]"
                                @click="onRowClick(node.row, $event)"
                                @contextmenu="onRowContextMenu(node.row, $event)"
                                @focus="table.setFocusedRow(node.key)"
                                @dragover="onRowDragOver(node, $event)"
                                @dragleave="onRowDragLeave(node, $event)"
                                @drop="onRowDrop(node, $event)"
                            >
                                <td
                                    v-if="selectionEnabled"
                                    role="gridcell"
                                    data-tabula-select-cell
                                    :style="getLeadingUtilityStyle('selection')"
                                    class="text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-8' : 'w-10',
                                        densityTokens.selectionCellPadding,
                                        getLeadingUtilityPinnedClass('selection', 'tbody'),
                                    ]"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="getRowCheckboxState(node.row).checked"
                                        :indeterminate="getRowCheckboxState(node.row).indeterminate"
                                        :aria-checked="getRowCheckboxState(node.row).ariaChecked"
                                        :disabled="!table.isRowSelectable(node.row)"
                                        :title="getSelectionCheckboxTitle(node.row)"
                                        :aria-description="
                                            hasUnloadedHint(node.row)
                                                ? translate(
                                                      schema,
                                                      plugin.t,
                                                      'tree.unloaded_children_hint',
                                                  )
                                                : undefined
                                        "
                                        :aria-label="
                                            translate(
                                                schema,
                                                plugin.t,
                                                'accessibility.select_row',
                                                {
                                                    key: resolveRowDisplayLabel(
                                                        node.row,
                                                        visibleColumnSchemas,
                                                    ),
                                                },
                                            )
                                        "
                                        data-tabula-stop-row-click
                                        class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                        @click.stop
                                        @change="onRowCheckboxChange(node.row, $event)"
                                    />
                                </td>

                                <td
                                    v-if="expandingEnabled"
                                    role="gridcell"
                                    data-tabula-expand-cell
                                    :style="getLeadingUtilityStyle('expanding')"
                                    class="text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-8' : 'w-10',
                                        densityTokens.utilityCellPadding,
                                        getLeadingUtilityPinnedClass('expanding', 'tbody'),
                                    ]"
                                >
                                    <button
                                        v-if="node.row._expandable !== false"
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-expand-btn="node.key"
                                        :aria-expanded="isRowDetailOpen(node.row)"
                                        :aria-label="
                                            isRowDetailOpen(node.row)
                                                ? translate(
                                                      schema,
                                                      plugin.t,
                                                      'accessibility.collapse_row',
                                                  )
                                                : translate(
                                                      schema,
                                                      plugin.t,
                                                      'accessibility.expand_row',
                                                  )
                                        "
                                        class="inline-flex items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        :class="densityTokens.utilityButtonSize"
                                        @click.stop="onToggleRowDetail(node.row)"
                                        @mouseenter="onHoverRowDetail(node.row)"
                                    >
                                        <component
                                            :is="
                                                isRowDetailOpen(node.row)
                                                    ? chevronDownIcon
                                                    : chevronRightIcon
                                            "
                                            class="h-4 w-4"
                                            :class="
                                                !isRowDetailOpen(node.row) ? 'rtl:rotate-180' : ''
                                            "
                                            aria-hidden="true"
                                        />
                                    </button>
                                </td>

                                <td
                                    v-for="col in visibleLeafColumns"
                                    :key="col.id"
                                    role="gridcell"
                                    :data-tabula-cell="col.id"
                                    :data-tabula-pin-edge="getPinEdgeAttr(col)"
                                    :title="node.row._cell_meta?.[col.id]?.tooltip ?? undefined"
                                    :style="getLeafCellStyle(col)"
                                    class="align-middle"
                                    :class="[
                                        densityTokens.cellPadding,
                                        cellWrapClass,
                                        alignmentClass(col.columnDef.meta?.align),
                                        getPinnedClass(col, 'tbody'),
                                        getCellToneClass(node.row, col.id),
                                        ui?.td,
                                    ]"
                                >
                                    <div
                                        :class="
                                            col.id === hierarchyColumnKey
                                                ? 'relative flex min-w-0 items-center gap-1.5'
                                                : 'min-w-0'
                                        "
                                        :style="
                                            col.id === hierarchyColumnKey
                                                ? {
                                                      '--tabula-tree-depth': String(node.depth),
                                                      '--tabula-tree-indent': `${tree.config.value.indent_px}px`,
                                                      paddingInlineStart:
                                                          'calc(var(--tabula-tree-depth, 0) * var(--tabula-tree-indent, 24px))',
                                                  }
                                                : undefined
                                        "
                                    >
                                        <template v-if="col.id === hierarchyColumnKey">
                                            <template
                                                v-if="
                                                    tree.config.value.show_connectors &&
                                                    node.depth > 0
                                                "
                                            >
                                                <span
                                                    v-for="level in node.depth"
                                                    :key="`rail-${level}`"
                                                    aria-hidden="true"
                                                    class="pointer-events-none absolute inset-y-0 border-s border-tabula-border/70"
                                                    :style="{
                                                        insetInlineStart: `calc(${level - 1} * var(--tabula-tree-indent, 24px) + 12px)`,
                                                    }"
                                                />
                                                <span
                                                    aria-hidden="true"
                                                    data-tabula-tree-connector
                                                    class="inline-block h-3 w-2.5 shrink-0 border-b border-s border-tabula-border"
                                                />
                                            </template>

                                            <span
                                                v-if="canReparentRow(node.row)"
                                                :data-tabula-tree-drag-handle="node.key"
                                                draggable="true"
                                                data-tabula-stop-row-click
                                                aria-hidden="true"
                                                :title="
                                                    translate(
                                                        schema,
                                                        plugin.t,
                                                        'tree.drag_handle',
                                                        { key: node.key },
                                                    )
                                                "
                                                class="inline-flex h-5 w-5 shrink-0 cursor-grab items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text active:cursor-grabbing"
                                                @click.stop
                                                @dragstart="onRowDragStart(node.row, $event)"
                                                @dragend="onRowDragEnd"
                                            >
                                                <component :is="gripIcon" class="h-3.5 w-3.5" />
                                            </span>

                                            <button
                                                v-if="node.hasChildren"
                                                type="button"
                                                data-tabula-stop-row-click
                                                :data-tabula-tree-toggle="node.key"
                                                :aria-expanded="node.isExpanded"
                                                :aria-label="
                                                    node.isExpanded
                                                        ? translate(
                                                              schema,
                                                              plugin.t,
                                                              'tree.collapse_row',
                                                          )
                                                        : translate(
                                                              schema,
                                                              plugin.t,
                                                              'tree.expand_row',
                                                          )
                                                "
                                                :disabled="node.depthCapped"
                                                class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-40"
                                                @click.stop="tree.toggleNode(node.key)"
                                            >
                                                <component
                                                    :is="
                                                        node.isLoadingChildren
                                                            ? refreshIcon
                                                            : node.isExpanded
                                                              ? chevronDownIcon
                                                              : chevronRightIcon
                                                    "
                                                    class="h-4 w-4"
                                                    :class="[
                                                        node.isLoadingChildren
                                                            ? 'animate-spin'
                                                            : '',
                                                        !node.isLoadingChildren && !node.isExpanded
                                                            ? 'rtl:rotate-180'
                                                            : '',
                                                    ]"
                                                />
                                            </button>
                                            <span
                                                v-else
                                                aria-hidden="true"
                                                class="inline-block h-6 w-6 shrink-0"
                                            />
                                        </template>

                                        <div class="min-w-0 flex-1">
                                            <div
                                                v-if="
                                                    resolveRollupInfo(
                                                        node,
                                                        resolveColumnSchema(col),
                                                    ) !== null &&
                                                    !isEditableOrInteractiveCell(
                                                        node.row,
                                                        resolveColumnSchema(col),
                                                    )
                                                "
                                                data-tabula-tree-rollup="true"
                                                :data-tabula-tree-rollup-aggregate="
                                                    resolveRollupInfo(
                                                        node,
                                                        resolveColumnSchema(col),
                                                    )!.aggregate
                                                "
                                                :title="
                                                    resolveRollupInfo(
                                                        node,
                                                        resolveColumnSchema(col),
                                                    )!.tooltip
                                                "
                                                :aria-label="
                                                    resolveRollupInfo(
                                                        node,
                                                        resolveColumnSchema(col),
                                                    )!.tooltip
                                                "
                                                class="inline-flex items-center gap-1.5 font-medium tabular-nums text-tabula-text/90"
                                            >
                                                <span
                                                    class="inline-flex items-center rounded bg-tabula-surface-subtle px-1 py-0.5 text-[10px] font-semibold uppercase text-tabula-muted"
                                                >
                                                    {{
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        )!.badge
                                                    }}
                                                </span>
                                                <span>
                                                    {{
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        )!.formatted
                                                    }}
                                                </span>
                                            </div>
                                            <div
                                                v-else
                                                class="flex min-w-0 items-center gap-1.5"
                                            >
                                                <div class="min-w-0 flex-1">
                                                    <slot
                                                        v-if="getCellSlot(col.id)"
                                                        :name="`cell-${col.id}`"
                                                        :row="node.row"
                                                        :value="node.row.cells[col.id]"
                                                        :cell="resolveSlotCell(node.row, col)"
                                                        :column="resolveColumnSchema(col)"
                                                        :invoke="
                                                            getRowCellInvoker(
                                                                table,
                                                                node.row,
                                                                col.id,
                                                            )
                                                        "
                                                    />
                                                    <component
                                                        :is="
                                                            resolveCellComponent(
                                                                resolveColumnSchema(col),
                                                            )
                                                        "
                                                        v-else
                                                        v-bind="
                                                            buildCellProps(
                                                                node.row,
                                                                resolveColumnSchema(col),
                                                            )
                                                        "
                                                    />
                                                </div>
                                                <span
                                                    v-if="
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        ) !== null
                                                    "
                                                    data-tabula-tree-rollup="true"
                                                    :data-tabula-tree-rollup-aggregate="
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        )!.aggregate
                                                    "
                                                    :title="
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        )!.tooltip
                                                    "
                                                    :aria-label="
                                                        resolveRollupInfo(
                                                            node,
                                                            resolveColumnSchema(col),
                                                        )!.tooltip
                                                    "
                                                    class="inline-flex shrink-0 items-center gap-1 rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] font-medium tabular-nums text-tabula-muted"
                                                >
                                                    <span>
                                                        {{
                                                            resolveRollupInfo(
                                                                node,
                                                                resolveColumnSchema(col),
                                                            )!.badge
                                                        }}
                                                    </span>
                                                    <span>
                                                        {{
                                                            resolveRollupInfo(
                                                                node,
                                                                resolveColumnSchema(col),
                                                            )!.formatted
                                                        }}
                                                    </span>
                                                </span>
                                            </div>
                                        </div>

                                        <template v-if="col.id === hierarchyColumnKey">
                                            <span
                                                v-if="visibleLockBadges.has(node.key)"
                                                :data-tabula-row-lock="node.key"
                                                class="inline-flex shrink-0 items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200"
                                            >
                                                <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                                                <span>{{ visibleLockBadges.get(node.key) }}</span>
                                            </span>

                                            <span
                                                v-if="
                                                    tree.config.value.show_child_counts &&
                                                    node.row._tree?.children_count !== null &&
                                                    node.row._tree?.children_count !== undefined &&
                                                    node.row._tree.children_count > 0
                                                "
                                                data-tabula-tree-child-count
                                                class="inline-flex shrink-0 items-center rounded-full bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] font-medium tabular-nums text-tabula-muted"
                                            >
                                                {{ node.row._tree.children_count }}
                                            </span>

                                            <template v-if="canReparentRow(node.row)">
                                                <button
                                                    type="button"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-tree-move-btn="node.key"
                                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-tabula-border bg-tabula-surface px-1.5 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    @click.stop="openMoveDialog(node.row)"
                                                >
                                                    {{ translate(schema, plugin.t, 'tree.move_row') }}
                                                </button>
                                                <button
                                                    v-if="canReorderSiblings(node.row)"
                                                    type="button"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-tree-move-up="node.key"
                                                    :aria-label="translate(schema, plugin.t, 'tree.move_up')"
                                                    :title="translate(schema, plugin.t, 'tree.move_up')"
                                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    @click.stop="moveRowSibling(node, 'up')"
                                                >
                                                    <component
                                                        :is="arrowUpIcon"
                                                        aria-hidden="true"
                                                        class="h-3.5 w-3.5"
                                                    />
                                                </button>
                                                <button
                                                    v-if="canReorderSiblings(node.row)"
                                                    type="button"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-tree-move-down="node.key"
                                                    :aria-label="translate(schema, plugin.t, 'tree.move_down')"
                                                    :title="translate(schema, plugin.t, 'tree.move_down')"
                                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    @click.stop="moveRowSibling(node, 'down')"
                                                >
                                                    <component
                                                        :is="arrowDownIcon"
                                                        aria-hidden="true"
                                                        class="h-3.5 w-3.5"
                                                    />
                                                </button>
                                            </template>
                                        </template>
                                    </div>
                                </td>

                                <td
                                    v-if="rowActionsEnabled"
                                    role="gridcell"
                                    data-tabula-row-actions
                                    :style="getRowActionsStyle()"
                                    class="whitespace-nowrap text-end align-middle"
                                    :class="[
                                        densityTokens.cellPadding,
                                        isRowActionsMenuOpen(node.key)
                                            ? getRowActionsPinnedClass('tbody', true)
                                            : getRowActionsPinnedClass('tbody'),
                                        ui?.td,
                                    ]"
                                >
                                    <slot
                                        v-if="slots['row-actions']"
                                        name="row-actions"
                                        :row="node.row"
                                        :actions="getVisibleRowActions(node.row)"
                                        :trigger="triggerRowAction"
                                    />
                                    <div
                                        v-else
                                        class="inline-flex items-center justify-end"
                                        :class="rowActionsMenuEnabled ? 'gap-1' : densityTokens.rowActionGroupGap"
                                    >
                                        <div
                                            v-if="
                                                rowActionsMenuEnabled &&
                                                getFlattenedRowActions(node.row).length > 0
                                            "
                                            data-tabula-row-action-group
                                            class="relative inline-block"
                                        >
                                            <button
                                                type="button"
                                                data-tabula-stop-row-click
                                                data-tabula-action-menu
                                                :data-tabula-row-actions-menu="node.key"
                                                :disabled="lockedByOtherKeys.has(node.key)"
                                                aria-haspopup="menu"
                                                :aria-expanded="openRowActionsMenuKey === node.key"
                                                :aria-label="rowActionsMenuLabel"
                                                class="inline-flex items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                :class="densityTokens.rowActionButton"
                                                @click.stop="toggleRowActionsMenu(node.key)"
                                                @keydown="
                                                    handleMenuTriggerKeydown($event, {
                                                        isOpen: openRowActionsMenuKey === node.key,
                                                        open: () => {
                                                            openRowGroupKey = null
                                                            openRowActionsMenuKey = node.key
                                                        },
                                                        close: () => {
                                                            openRowActionsMenuKey = null
                                                        },
                                                        waitForRender: nextTick,
                                                        stopPropagationOnNav: true,
                                                    })
                                                "
                                            >
                                                <template
                                                    v-if="
                                                        schema.row_actions_menu?.trigger_style ===
                                                        'button'
                                                    "
                                                >
                                                    <span>{{ rowActionsMenuLabel }}</span>
                                                    <component
                                                        :is="chevronDownIcon"
                                                        class="h-3.5 w-3.5"
                                                    />
                                                </template>
                                                <template v-else>
                                                    <component
                                                        :is="moreHorizontalIcon"
                                                        class="h-4 w-4"
                                                    />
                                                    <span class="sr-only">{{
                                                        rowActionsMenuLabel
                                                    }}</span>
                                                </template>
                                            </button>
                                            <div
                                                v-if="openRowActionsMenuKey === node.key"
                                                role="menu"
                                                class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start shadow-lg"
                                                @keydown="
                                                    handleMenuKeydown($event, {
                                                        closeMenu: () => {
                                                            openRowActionsMenuKey = null
                                                        },
                                                        stopPropagationOnNav: true,
                                                    })
                                                "
                                            >
                                                <button
                                                    v-for="act in getFlattenedRowActions(node.row)"
                                                    :key="act.key"
                                                    type="button"
                                                    role="menuitem"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-action="act.key"
                                                    :disabled="
                                                        lockedByOtherKeys.has(node.key) ||
                                                        resolveRowActionDisabledReason(
                                                            act,
                                                            node.row,
                                                        ) !== null
                                                    "
                                                    :title="
                                                        resolveRowActionDisabledReason(
                                                            act,
                                                            node.row,
                                                        ) ?? undefined
                                                    "
                                                    class="flex w-full items-center gap-2 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                                    :class="[
                                                        act.variant === 'danger'
                                                            ? 'text-tabula-danger'
                                                            : '',
                                                        densityTokens.rowActionMenuItemPadding,
                                                    ]"
                                                    @click.stop="triggerRowAction(act, node.row)"
                                                >
                                                    <span>{{
                                                        resolveRowActionLabel(act, node.row)
                                                    }}</span>
                                                </button>
                                            </div>
                                        </div>
                                        <template v-else-if="!rowActionsMenuEnabled">
                                            <template
                                                v-for="action in getVisibleRowActions(node.row)"
                                                :key="action.key"
                                            >
                                            <div
                                                v-if="action.type === 'group'"
                                                data-tabula-row-action-group
                                                class="relative inline-block"
                                            >
                                                <button
                                                    type="button"
                                                    data-tabula-stop-row-click
                                                    data-tabula-action-menu
                                                    :data-tabula-action="action.key"
                                                    :disabled="lockedByOtherKeys.has(node.key)"
                                                    aria-haspopup="menu"
                                                    :aria-expanded="
                                                        openRowGroupKey ===
                                                        `${node.key}:${action.key}`
                                                    "
                                                    :aria-label="action.label"
                                                    class="inline-flex items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                    :class="densityTokens.rowActionButton"
                                                    @click.stop="
                                                        toggleRowActionGroup(node.key, action.key)
                                                    "
                                                    @keydown="
                                                        handleMenuTriggerKeydown($event, {
                                                            isOpen:
                                                                openRowGroupKey ===
                                                                `${node.key}:${action.key}`,
                                                            open: () => {
                                                                openRowActionsMenuKey = null
                                                                openRowGroupKey = `${node.key}:${action.key}`
                                                            },
                                                            close: () => {
                                                                openRowGroupKey = null
                                                            },
                                                            waitForRender: nextTick,
                                                            stopPropagationOnNav: true,
                                                        })
                                                    "
                                                >
                                                    <template v-if="isEllipsisGroup(action)">
                                                        <component
                                                            :is="moreHorizontalIcon"
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        <span class="sr-only">{{
                                                            action.label
                                                        }}</span>
                                                    </template>
                                                    <template
                                                        v-else-if="
                                                            action.trigger_style === 'button'
                                                        "
                                                    >
                                                        <span>{{ action.label }}</span>
                                                        <component
                                                            :is="chevronDownIcon"
                                                            class="h-3.5 w-3.5"
                                                        />
                                                    </template>
                                                    <template v-else>
                                                        <component
                                                            :is="moreVerticalIcon"
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        <span class="sr-only">{{
                                                            action.label
                                                        }}</span>
                                                    </template>
                                                </button>
                                                <div
                                                    v-if="
                                                        openRowGroupKey ===
                                                        `${node.key}:${action.key}`
                                                    "
                                                    role="menu"
                                                    class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start shadow-lg"
                                                    @keydown="
                                                        handleMenuKeydown($event, {
                                                            closeMenu: () => {
                                                                openRowGroupKey = null
                                                            },
                                                            stopPropagationOnNav: true,
                                                        })
                                                    "
                                                >
                                                    <button
                                                        v-for="child in action.actions"
                                                        :key="child.key"
                                                        type="button"
                                                        role="menuitem"
                                                        data-tabula-stop-row-click
                                                        :data-tabula-action="child.key"
                                                        :disabled="
                                                            lockedByOtherKeys.has(node.key) ||
                                                            resolveRowActionDisabledReason(
                                                                child,
                                                                node.row,
                                                            ) !== null
                                                        "
                                                        :title="
                                                            resolveRowActionDisabledReason(
                                                                child,
                                                                node.row,
                                                            ) ?? undefined
                                                        "
                                                        class="flex w-full items-center gap-2 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                                        :class="[
                                                            child.variant === 'danger'
                                                                ? 'text-tabula-danger'
                                                                : '',
                                                            densityTokens.rowActionMenuItemPadding,
                                                        ]"
                                                        @click.stop="
                                                            triggerRowAction(child, node.row)
                                                        "
                                                    >
                                                        <span>{{
                                                            resolveRowActionLabel(child, node.row)
                                                        }}</span>
                                                    </button>
                                                </div>
                                            </div>
                                            <button
                                                v-else
                                                type="button"
                                                data-tabula-stop-row-click
                                                :data-tabula-action="action.key"
                                                :disabled="
                                                    lockedByOtherKeys.has(node.key) ||
                                                    resolveRowActionDisabledReason(
                                                        action,
                                                        node.row,
                                                    ) !== null
                                                "
                                                :aria-label="
                                                    action.icon_only
                                                        ? resolveRowActionLabel(action, node.row)
                                                        : undefined
                                                "
                                                :title="
                                                    resolveRowActionDisabledReason(
                                                        action,
                                                        node.row,
                                                    ) ??
                                                    (action.icon_only
                                                        ? resolveRowActionLabel(action, node.row)
                                                        : undefined)
                                                "
                                                class="inline-flex items-center justify-center gap-1 rounded border font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                :class="[
                                                    ACTION_VARIANT_CLASSES[action.variant],
                                                    densityTokens.rowActionButton,
                                                ]"
                                                @click.stop="triggerRowAction(action, node.row)"
                                            >
                                                <component
                                                    :is="
                                                        action.icon
                                                            ? resolveIcon(action.icon, plugin.icons)
                                                            : moreHorizontalIcon
                                                    "
                                                    v-if="action.icon || action.icon_only"
                                                    class="h-3.5 w-3.5"
                                                />
                                                <span :class="action.icon_only ? 'sr-only' : ''">{{
                                                    resolveRowActionLabel(action, node.row)
                                                }}</span>
                                            </button>
                                            </template>
                                        </template>
                                    </div>
                                </td>
                            </tr>

                            <tr
                                v-if="
                                    expandingEnabled &&
                                    !isSlideOverDetail &&
                                    isRowExpandedInGrid(node.key)
                                "
                                role="row"
                                :data-tabula-detail-row="node.key"
                                :data-tabula-expanded-row="node.key"
                                class="bg-tabula-surface-subtle/50"
                            >
                                <td
                                    :colspan="visibleColumnCount"
                                    role="gridcell"
                                    :class="densityTokens.expandedRowPadding"
                                >
                                    <TableExpandableRow
                                        :table="table"
                                        :row="node.row"
                                        :components="components"
                                        :ui="ui"
                                    >
                                        <template v-if="slots['row-detail']" #row-detail="slotProps">
                                            <slot name="row-detail" v-bind="slotProps" />
                                        </template>
                                    </TableExpandableRow>
                                </td>
                            </tr>

                            <tr
                                v-if="
                                    node.isExpanded &&
                                    node.isLoadingChildren &&
                                    !tree.hasLoadedChildrenInBucket(node.key)
                                "
                                role="row"
                                :aria-level="node.depth + 2"
                                :data-tabula-tree-loading-children="node.key"
                                class="bg-tabula-surface-subtle/20 text-xs text-tabula-muted"
                            >
                                <td :colspan="visibleColumnCount" role="gridcell" class="px-4 py-2">
                                    <div
                                        class="flex items-center gap-2"
                                        :style="{
                                            paddingInlineStart: `${(node.depth + 1) * tree.config.value.indent_px}px`,
                                        }"
                                    >
                                        <component :is="refreshIcon" class="h-3.5 w-3.5 animate-spin" />
                                        <span>
                                            {{ translate(schema, plugin.t, 'tree.loading_children') }}
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        </template>

                        <tr
                            v-else-if="node.kind === 'load_more'"
                            role="row"
                            :aria-level="node.depth + 1"
                            :data-tabula-tree-load-more="node.parentKey"
                            class="bg-tabula-surface-subtle/20 text-xs"
                            @click="tree.loadMoreChildren(node.parentKey)"
                        >
                            <td :colspan="visibleColumnCount" role="gridcell" class="px-4 py-1.5">
                                <div
                                    :style="{
                                        paddingInlineStart: `${node.depth * tree.config.value.indent_px}px`,
                                    }"
                                >
                                    <button
                                        type="button"
                                        data-tabula-stop-row-click
                                        :disabled="node.isLoading"
                                        class="inline-flex items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-accent hover:bg-tabula-surface-subtle disabled:opacity-50"
                                        @click.stop="tree.loadMoreChildren(node.parentKey)"
                                    >
                                        <component
                                            v-if="node.isLoading"
                                            :is="refreshIcon"
                                            class="h-3 w-3 animate-spin"
                                        />
                                        <span>
                                            {{
                                                node.remainingCount !== null
                                                    ? translate(
                                                          schema,
                                                          plugin.t,
                                                          'tree.load_more_remaining',
                                                          { count: node.remainingCount },
                                                      )
                                                    : translate(
                                                          schema,
                                                          plugin.t,
                                                          'tree.load_more_children',
                                                      )
                                            }}
                                        </span>
                                    </button>
                                </div>
                            </td>
                        </tr>

                        <tr
                            v-else-if="node.kind === 'error'"
                            role="row"
                            :aria-level="node.depth + 1"
                            :data-tabula-tree-children-error="node.parentKey"
                            class="bg-rose-50/40 text-xs text-tabula-danger dark:bg-rose-950/25"
                        >
                            <td :colspan="visibleColumnCount" role="gridcell" class="px-4 py-2">
                                <div
                                    class="flex items-center gap-2"
                                    :style="{
                                        paddingInlineStart: `${node.depth * tree.config.value.indent_px}px`,
                                    }"
                                >
                                    <component :is="alertCircleIcon" class="h-3.5 w-3.5 shrink-0" />
                                    <span>{{ node.error }}</span>
                                    <button
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-tree-retry-children="node.parentKey"
                                        class="rounded border border-current px-2 py-0.5 font-medium hover:bg-rose-100/60 dark:hover:bg-rose-900/40"
                                        @click.stop="tree.retryChildren(node.parentKey)"
                                    >
                                        {{ translate(schema, plugin.t, 'tree.retry_children') }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </template>

                    <tr
                        v-if="isVirtualMode && virtualLayout.bottomSpacerHeight > 0"
                        aria-hidden="true"
                        data-tabula-virtual-spacer="bottom"
                    >
                        <td
                            :colspan="visibleColumnCount"
                            :style="{
                                height: `${virtualLayout.bottomSpacerHeight}px`,
                                padding: 0,
                                border: 0,
                            }"
                        />
                    </tr>
                </template>
            </tbody>

            <tfoot
                v-if="hasSummaries && tree.visibleNodes.value.length > 0"
                :class="[
                    isMinimal
                        ? 'border-t border-tabula-border/50 bg-tabula-surface text-xs font-medium text-tabula-text'
                        : 'border-t border-tabula-border bg-tabula-surface-subtle text-xs font-semibold text-tabula-text',
                    effectiveMaxHeight ? 'sticky bottom-0 z-20' : '',
                    ui?.tfoot,
                ]"
            >
                <tr role="row">
                    <td
                        v-if="selectionEnabled"
                        role="gridcell"
                        :style="getLeadingUtilityStyle('selection')"
                        :class="[
                            densityTokens.selectionSummaryPadding,
                            getLeadingUtilityPinnedClass('selection', 'tfoot'),
                        ]"
                    />
                    <td
                        v-if="expandingEnabled"
                        role="gridcell"
                        :style="getLeadingUtilityStyle('expanding')"
                        :class="[
                            densityTokens.utilitySummaryPadding,
                            getLeadingUtilityPinnedClass('expanding', 'tfoot'),
                        ]"
                    />
                    <td
                        v-for="col in visibleLeafColumns"
                        :key="`sum-${col.id}`"
                        role="gridcell"
                        :style="getLeafCellStyle(col)"
                        :class="[
                            densityTokens.summaryPadding,
                            alignmentClass(col.columnDef.meta?.align),
                            getPinnedClass(col, 'tfoot'),
                        ]"
                    >
                        <slot
                            v-if="getSummarySlot(col.id)"
                            :name="`summary-${col.id}`"
                            :summaries="table.summaries.value[col.id] ?? []"
                            :column="resolveColumnSchema(col)"
                        />
                        <div v-else class="space-y-0.5">
                            <div
                                v-for="item in table.summaries.value[col.id] ?? []"
                                :key="item.key"
                                class="tabular-nums"
                            >
                                <span class="text-tabula-muted">{{ item.label }}: </span>
                                <span>{{ renderSummaryValue(item, col) }}</span>
                            </div>
                        </div>
                    </td>
                    <td
                        v-if="rowActionsEnabled"
                        role="gridcell"
                        :style="getRowActionsStyle()"
                        :class="[densityTokens.summaryPadding, getRowActionsPinnedClass('tfoot')]"
                    />
                </tr>
            </tfoot>
        </table>

        <slot name="scroll-footer" />

        <div
            v-if="moveDialogRowKey !== null"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
            @click.self="closeMoveDialog()"
            @keydown.escape.prevent.stop="closeMoveDialog()"
        >
            <div
                ref="moveDialogEl"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="moveDialogTitleId"
                data-tabula-tree-move-dialog
                class="w-full max-w-sm space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-4 shadow-xl"
            >
                <h3 :id="moveDialogTitleId" class="text-sm font-semibold text-tabula-text">
                    {{ translate(schema, plugin.t, 'tree.move_to_parent') }}
                </h3>
                <label :for="moveDialogSelectId" class="sr-only">
                    {{ translate(schema, plugin.t, 'tree.move_to_parent') }}
                </label>
                <select
                    :id="moveDialogSelectId"
                    v-model="moveTargetParentKey"
                    data-tabula-tree-move-select
                    :aria-label="translate(schema, plugin.t, 'tree.move_to_parent')"
                    class="w-full rounded border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text"
                >
                    <option
                        v-for="opt in moveCandidateTargets"
                        :key="opt.key"
                        :value="opt.key"
                    >
                        {{ '— '.repeat(opt.depth) }}{{ opt.label }}
                    </option>
                </select>
                <div class="flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded border border-tabula-border px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="closeMoveDialog()"
                    >
                        {{ translate(schema, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-tree-move-confirm
                        class="rounded bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90"
                        @click="confirmMoveDialog()"
                    >
                        {{ translate(schema, plugin.t, 'actions.confirm') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

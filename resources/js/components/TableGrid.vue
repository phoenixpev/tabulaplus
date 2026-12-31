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
    type Component,
    type ComputedRef,
    type Ref,
} from 'vue'
import type { Cell, Column, Header, Row } from '@tanstack/vue-table'
import { formatSummaryItem, isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    coerceAttachmentCellValue,
    hasExternalFileDrag,
} from '../utils/attachments'
import {
    normalizeMaxHeight,
    parseNumericPx,
    shallowEqualNumberRecords,
} from '../utils/layout'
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
    getColumnPinZone,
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
import { resolveMoneyCurrency, resolveRowDisplayLabel } from '../utils/cellValues'
import { getFilterSlotNames } from '../utils/slots'
import {
    CELL_TONE_CLASSES,
    getSkeletonBarWidthClass,
    resolveCellFormattingPresentation,
    resolveFormattingBadgeClasses,
    resolveFormattingDotClasses,
    resolveFormattingRowBorderStartClass,
    resolveFormattingSurfaceClasses,
} from '../utils/styles'
import type { ResolvedFormattingStyle } from '../utils/conditionalFormatting'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { useVirtualMeasurement } from '../composables/useVirtualMeasurement'
import { useGridRangeSelection } from '../composables/useGridRangeSelection'
import {
    useSpreadsheetEditing,
    type UseSpreadsheetEditingExtendedReturn,
} from '../composables/useSpreadsheetEditing'
import {
    useGridFindReplace,
    type UseGridFindReplaceExtendedReturn,
} from '../composables/useGridFindReplace'
import { getServerTableRuntimeBridge } from '../transports/types'
import { escapeSelectorAttr, isTypingTarget } from '../utils/dom'
import {
    doesRowMatchGroup,
    encodeGroupPath,
    flattenGroupTree,
    type FlattenedGroupNode,
} from '../utils/grouping'
import { gridCellCoordKey } from '../utils/spreadsheet'
import {
    handleMenuKeydown,
    handleMenuTriggerKeydown,
    isEllipsisGroup,
} from '../utils/menuKeyboard'
import {
    computeScaledWheelStep,
    computeScrollTopForIndexFloat,
    computeScrollTopForRow,
    computeVirtualLayout,
    computeVirtualMetrics,
    getVirtualGridBridge,
    MAX_VIRTUAL_SCROLL_HEIGHT,
    normalizeWheelDeltaY,
    VIRTUAL_ROW_HEIGHT_BY_DENSITY,
    type VirtualAnchor,
    type VirtualLayout,
} from '../utils/virtualScroll'
import type {
    CellSlotProps,
    DataTableUiClasses,
    FilterSlotProps,
    GridCellCoord,
    HeaderSlotProps,
    NormalizedGridCellRange,
    ServerTableFeatures,
    TableComponentEntry,
    UseGridFindReplaceReturn,
    UseGridRangeSelectionReturn,
    UseServerTableReturn,
    UseSpreadsheetEditingReturn,
} from '../types/components'
import type {
    HygieneSeverity,
    HygieneTab,
    TableRowHygieneMeta,
} from '../types/hygiene'
import type {
    ActionSchema,
    ColumnSchema,
    EmptyStateSchema,
    FilterSchema,
} from '../types/schema'
import type {
    ComparisonMeta,
    ComparisonMetricPayload,
    ComparisonSentiment,
    ComparisonSparklinePayload,
    RowDetailPayload,
    SummaryComparisonPayload,
    TableGroupItem,
    TableRow,
    TableSummaryItem,
} from '../types/wire'
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    getRowCellInvoker,
    getVisibleRowActions as filterVisibleRowActions,
    handleRowSurfaceClick,
    isRowHistoryActionVisible,
    openRowDetail,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from './rowHelpers'

const TableExpandableRow = defineAsyncComponent(() => import('@tabula/components/TableExpandableRow.vue'))
const TableFilters = defineAsyncComponent(() => import('@tabula/components/TableFilters.vue'))
const TableVarianceBadge = defineAsyncComponent(() => import('@tabula/components/TableVarianceBadge.vue'))
const TableComparisonSparkline = defineAsyncComponent(() => import('@tabula/components/TableComparisonSparkline.vue'))
const {
    table: tableController,
    components,
    ui,
    topScrollbar = undefined,
    maxHeight = undefined,
    rangeSelection = undefined,
    spreadsheetEditing = undefined,
    findReplace = undefined,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
    topScrollbar?: boolean | undefined
    maxHeight?: string | number | null | undefined
    rangeSelection?: UseGridRangeSelectionReturn | undefined
    spreadsheetEditing?: UseSpreadsheetEditingReturn | undefined
    findReplace?: UseGridFindReplaceReturn | undefined
}>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    'row-contextmenu': [row: TableRow<TCells>, event: MouseEvent]
    'open-formatting': [targetColumn: string]
    'open-ai-diagnostics': []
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
              comparison?: ComparisonMeta | null | undefined
          }) => unknown)
        | undefined
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()

const sortAscIcon = computed(() => resolveIcon('sortAsc', plugin.icons))
const sortDescIcon = computed(() => resolveIcon('sortDesc', plugin.icons))
const sortNeutralIcon = computed(() => resolveIcon('sortNeutral', plugin.icons))
const moreVerticalIcon = computed(() => resolveIcon('moreVertical', plugin.icons))
const moreHorizontalIcon = computed(() => resolveIcon('moreHorizontal', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const messageSquareIcon = computed(() => resolveIcon('messageSquare', plugin.icons))
const alertCircleIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const gitMergeIcon = computed(() => resolveIcon('gitMerge', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(tableController.schema.value))

const openRowGroupKey = shallowRef<string | null>(null)
const openRowActionsMenuKey = shallowRef<string | null>(null)
const openColMenuKey = shallowRef<string | null>(null)
const collapsedGroupKeys = shallowRef<ReadonlySet<string>>(new Set())
const draggedRowKey = shallowRef<string | null>(null)
const fileDropRowKey = shallowRef<string | null>(null)
const draggedColumnKey = shallowRef<string | null>(null)
const dragOverColumnKey = shallowRef<string | null>(null)
const dragOverColumnEdge = shallowRef<'start' | 'end' | null>(null)
const activeResizeColumnKey = shallowRef<string | null>(null)

const reorderEnabled = computed(
    () => tableController.schema.value.capabilities.reorderable,
)

const rowPinningEnabled = computed(
    () =>
        tableController.schema.value.capabilities.row_pinning ||
        tableController.rows.value.some(
            (row) => row._pinned === 'top' || row._pinned === 'bottom',
        ),
)

const selectionEnabled = computed(
    () =>
        tableController.schema.value.capabilities.row_selection ||
        tableController.schema.value.selection.enabled,
)

const expandingEnabled = computed(
    () =>
        tableController.schema.value.capabilities.row_expanding ||
        tableController.schema.value.row_component !== null,
)

const isSlideOverDetail = computed(
    () => tableController.schema.value.row_component?.presentation === 'slide_over',
)

const rowHistoryActionEnabled = computed(() =>
    isRowHistoryActionVisible(
        tableController.schema.value,
        tableController.endpoints.value,
        'row_actions',
    ),
)

const rowActionsEnabled = computed(
    () => tableController.schema.value.row_actions.length > 0 || rowHistoryActionEnabled.value,
)

const headerGroups = computed(() =>
    tableController.table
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
    ...tableController.table.getStartVisibleLeafColumns(),
    ...tableController.table.getCenterVisibleLeafColumns(),
    ...tableController.table.getEndVisibleLeafColumns(),
])
const topPinnedRows = computed(() => tableController.table.getTopRows())
const bottomPinnedRows = computed(() => tableController.table.getBottomRows())
const pinnedRowKeySet = computed<Set<string>>(() => {
    const keys = new Set<string>()
    for (const row of topPinnedRows.value) {
        keys.add(row.original._key)
    }
    for (const row of bottomPinnedRows.value) {
        keys.add(row.original._key)
    }
    return keys
})
const centerRows = computed(() =>
    tableController.table
        .getCenterRows()
        .filter((row) => !pinnedRowKeySet.value.has(row.original._key)),
)
const bodyRows = computed(() => [
    ...topPinnedRows.value,
    ...centerRows.value,
    ...bottomPinnedRows.value,
])

const visibleColumnCount = computed(() =>
    Math.max(
        1,
        visibleLeafColumns.value.length +
            (reorderEnabled.value ? 1 : 0) +
            (rowPinningEnabled.value ? 1 : 0) +
            (selectionEnabled.value ? 1 : 0) +
            (expandingEnabled.value ? 1 : 0) +
            (rowActionsEnabled.value ? 1 : 0),
    ),
)

interface RenderedRowSection {
    id: string
    sectionType: 'top' | 'center' | 'bottom' | 'group'
    group?: TableGroupItem | undefined
    depth?: number | undefined
    path?: string | undefined
    collapseKey?: string | undefined
    isCollapsed?: boolean | undefined
    rows: readonly Row<ServerTableFeatures, TableRow<TCells>>[]
}

const primaryGroupByKey = computed<string>(
    () => tableController.groupByLevels?.value?.[0] ?? tableController.groupBy.value ?? '',
)

const activeGroupByLevels = computed<readonly string[]>(() => {
    const levels = tableController.groupByLevels?.value
    if (levels && levels.length > 0) {
        return levels
    }
    return primaryGroupByKey.value !== '' ? [primaryGroupByKey.value] : []
})

const isServerGrouped = computed(
    () =>
        activeGroupByLevels.value.length > 0 &&
        tableController.groups.value.length > 0,
)

function getGroupCollapseKey(node: FlattenedGroupNode): string {
    return node.depth === 0 && node.group.path === undefined ? node.group.key : node.path
}

function matchesDateBucketPrefix(rawStr: string, bucketKey: string): boolean {
    if (!DATE_GROUP_KEY_REGEX.test(bucketKey) || !rawStr.startsWith(bucketKey)) {
        return false
    }
    const boundary = rawStr.charAt(bucketKey.length)
    return boundary === '-' || boundary === 'T' || boundary === ' '
}

function matchMultiLevelSegments(
    row: TableRow<TCells>,
    node: FlattenedGroupNode,
    levelKeys: readonly string[],
): boolean {
    if (node.pathKeys.length === 0 || levelKeys.length < node.pathKeys.length) {
        return false
    }
    for (let i = 0; i < node.pathKeys.length; i++) {
        const expected = node.pathKeys[i]!
        const colKey = levelKeys[i]!
        const rawVal = row.cells[colKey]
        if (rawVal === null || rawVal === undefined) {
            if (expected !== '' && expected !== '__null__') {
                return false
            }
            continue
        }
        const strVal = String(rawVal)
        if (strVal !== expected && !matchesDateBucketPrefix(strVal, expected)) {
            return false
        }
    }
    return true
}

const DATE_GROUP_KEY_REGEX = /^\d{4}(?:-\d{2}(?:-\d{2})?)?$/
const DATE_PREFIX_LENGTHS = [4, 7, 10] as const
const renderedSections = computed<RenderedRowSection[]>(() => {
    const sections: RenderedRowSection[] = []

    if (topPinnedRows.value.length > 0) {
        sections.push({
            id: '_pinned_top',
            sectionType: 'top',
            rows: topPinnedRows.value,
        })
    }

    if (isServerGrouped.value && primaryGroupByKey.value !== '') {
        const groupKeyCol = primaryGroupByKey.value
        const groups = tableController.groups.value
        const allNodes = flattenGroupTree(groups)
        const visibleNodes = flattenGroupTree(groups, collapsedGroupKeys.value)
        const isMultiLevelTree = allNodes.some((node) => node.depth > 0 || !node.isLeaf)
        const groupedRows: Row<ServerTableFeatures, TableRow<TCells>>[][] = Array.from(
            { length: allNodes.length },
            () => [],
        )
        const leftover: Row<ServerTableFeatures, TableRow<TCells>>[] = []

        if (!isMultiLevelTree) {
            const groupCount = allNodes.length
            const explicitRowToGroup = new Map<string, number>()
            const keyToGroup = new Map<string, number>()
            const datePrefixToGroup = new Map<string, number>()

            for (let idx = 0; idx < groupCount; idx++) {
                const group = allNodes[idx]!.group
                if (!keyToGroup.has(group.key)) {
                    keyToGroup.set(group.key, idx)
                }
                if (DATE_GROUP_KEY_REGEX.test(group.key) && !datePrefixToGroup.has(group.key)) {
                    datePrefixToGroup.set(group.key, idx)
                }
                if (Array.isArray(group.rows)) {
                    for (const entry of group.rows) {
                        if (!explicitRowToGroup.has(entry._key)) {
                            explicitRowToGroup.set(entry._key, idx)
                        }
                    }
                }
            }

            const emptyNullIdx = keyToGroup.get('') ?? Number.POSITIVE_INFINITY
            const tokenNullIdx = keyToGroup.get('__null__') ?? Number.POSITIVE_INFINITY
            const nullGroupIdx = Math.min(emptyNullIdx, tokenNullIdx)
            const hasDatePrefixes = datePrefixToGroup.size > 0

            for (const row of centerRows.value) {
                const orig = row.original
                let bestIdx = explicitRowToGroup.get(orig._key) ?? Number.POSITIVE_INFINITY

                const metaGroup = orig.meta['_group_key'] ?? orig.meta['_group']
                if (typeof metaGroup === 'string') {
                    const metaIdx = keyToGroup.get(metaGroup)
                    if (metaIdx !== undefined && metaIdx < bestIdx) {
                        bestIdx = metaIdx
                    }
                }

                const rawVal = orig.cells[groupKeyCol]
                if (rawVal === null || rawVal === undefined) {
                    if (nullGroupIdx < bestIdx) {
                        bestIdx = nullGroupIdx
                    }
                } else {
                    const strVal = String(rawVal)
                    const exactIdx = keyToGroup.get(strVal)
                    if (exactIdx !== undefined && exactIdx < bestIdx) {
                        bestIdx = exactIdx
                    }
                    if (hasDatePrefixes) {
                        for (const len of DATE_PREFIX_LENGTHS) {
                            if (strVal.length > len) {
                                const boundary = strVal.charAt(len)
                                if (boundary === '-' || boundary === 'T' || boundary === ' ') {
                                    const prefixIdx = datePrefixToGroup.get(strVal.slice(0, len))
                                    if (prefixIdx !== undefined && prefixIdx < bestIdx) {
                                        bestIdx = prefixIdx
                                    }
                                }
                            }
                        }
                    }
                }

                if (bestIdx < groupCount) {
                    groupedRows[bestIdx]!.push(row)
                } else {
                    leftover.push(row)
                }
            }
        } else {
            const pathToNodeIdx = new Map<string, number>()
            const explicitRowToNodeIdx = new Map<string, number>()
            const leafIndices: number[] = []

            for (let idx = 0; idx < allNodes.length; idx++) {
                const node = allNodes[idx]!
                if (!pathToNodeIdx.has(node.path) || node.isLeaf) {
                    pathToNodeIdx.set(node.path, idx)
                }
                if (node.isLeaf) {
                    leafIndices.push(idx)
                }
                if (Array.isArray(node.group.rows)) {
                    for (const entry of node.group.rows) {
                        const existingIdx = explicitRowToNodeIdx.get(entry._key)
                        if (existingIdx === undefined || node.isLeaf || node.depth > allNodes[existingIdx]!.depth) {
                            explicitRowToNodeIdx.set(entry._key, idx)
                        }
                    }
                }
            }

            const levelKeys = activeGroupByLevels.value

            for (const row of centerRows.value) {
                const orig = row.original
                let matchedIdx: number | undefined = explicitRowToNodeIdx.get(orig._key)

                if (matchedIdx === undefined) {
                    const metaPath = orig.meta['_group_path']
                    if (typeof metaPath === 'string' && metaPath !== '') {
                        matchedIdx = pathToNodeIdx.get(metaPath)
                        if (matchedIdx === undefined) {
                            let cursor = metaPath
                            while (cursor.includes('/')) {
                                cursor = cursor.slice(0, cursor.lastIndexOf('/'))
                                const ancestorIdx = pathToNodeIdx.get(cursor)
                                if (ancestorIdx !== undefined) {
                                    matchedIdx = ancestorIdx
                                    break
                                }
                            }
                        }
                    }
                }

                if (matchedIdx === undefined && levelKeys.length > 0) {
                    const rowSegments = levelKeys.map((key) => {
                        const rawVal = orig.cells[key]
                        return rawVal === null || rawVal === undefined ? '' : String(rawVal)
                    })
                    const encodedRowPath = encodeGroupPath(rowSegments)
                    matchedIdx = pathToNodeIdx.get(encodedRowPath)
                }

                if (matchedIdx === undefined) {
                    for (const leafIdx of leafIndices) {
                        const leafNode = allNodes[leafIdx]!
                        if (
                            matchMultiLevelSegments(orig, leafNode, levelKeys) ||
                            (levelKeys.length === 1 && doesRowMatchGroup(orig, leafNode.group, groupKeyCol))
                        ) {
                            matchedIdx = leafIdx
                            break
                        }
                    }
                }

                if (matchedIdx !== undefined) {
                    groupedRows[matchedIdx]!.push(row)
                } else {
                    leftover.push(row)
                }
            }
        }

        const allIdxByCollapseKey = new Map<string, number>()
        for (let idx = 0; idx < allNodes.length; idx++) {
            const key = getGroupCollapseKey(allNodes[idx]!)
            if (!allIdxByCollapseKey.has(key)) {
                allIdxByCollapseKey.set(key, idx)
            }
        }

        for (const node of visibleNodes) {
            const collapseKey = getGroupCollapseKey(node)
            const allIdx = allIdxByCollapseKey.get(collapseKey)
            sections.push({
                id: `group:${node.depth}:${node.path}:${node.group.key}`,
                sectionType: 'group',
                group: node.group,
                depth: node.depth,
                path: node.path,
                collapseKey,
                isCollapsed: node.isCollapsed,
                rows:
                    node.isCollapsed || allIdx === undefined
                        ? []
                        : groupedRows[allIdx]!,
            })
        }

        if (leftover.length > 0) {
            sections.push({
                id: '_center_remaining',
                sectionType: 'center',
                rows: leftover,
            })
        }
    } else if (centerRows.value.length > 0) {
        sections.push({
            id: '_center',
            sectionType: 'center',
            rows: centerRows.value,
        })
    }

    if (bottomPinnedRows.value.length > 0) {
        sections.push({
            id: '_pinned_bottom',
            sectionType: 'bottom',
            rows: bottomPinnedRows.value,
        })
    }

    return sections
})

const isGroupsTruncated = computed<boolean>(
    () =>
        isServerGrouped.value &&
        tableController.meta.value.groups_truncated === true,
)

const totalLeafGroupCount = computed<number>(() => {
    if (!isServerGrouped.value) {
        return 0
    }
    const allNodes = flattenGroupTree(tableController.groups.value)
    return allNodes.filter((node) => node.isLeaf).length
})

function toggleGroupCollapsed(collapseKey: string): void {
    const next = new Set(collapsedGroupKeys.value)
    if (next.has(collapseKey)) {
        next.delete(collapseKey)
    } else {
        next.add(collapseKey)
    }
    collapsedGroupKeys.value = next
}

function getGroupColumnSubtotals(group: TableGroupItem, colId: string): readonly TableSummaryItem[] {
    const summaryItems = group.summaries?.[colId]
    if (summaryItems && summaryItems.length > 0) {
        return summaryItems
    }
    const subtotalVal = group.subtotals?.[colId]
    if (subtotalVal !== undefined) {
        return [
            {
                key: 'subtotal',
                label: '',
                value: subtotalVal,
                scope: 'filtered',
            },
        ]
    }
    return []
}

const manualTopPinnedKeySet = computed<ReadonlySet<string>>(
    () => new Set(tableController.rowPinning.value.top),
)
const manualBottomPinnedKeySet = computed<ReadonlySet<string>>(
    () => new Set(tableController.rowPinning.value.bottom),
)

function isRowPinned(rowKey: string): boolean {
    return manualTopPinnedKeySet.value.has(rowKey) || manualBottomPinnedKeySet.value.has(rowKey)
}

function getRowPinnedPosition(rowKey: string): 'top' | 'bottom' | false {
    if (manualTopPinnedKeySet.value.has(rowKey)) {
        return 'top'
    }
    if (manualBottomPinnedKeySet.value.has(rowKey)) {
        return 'bottom'
    }
    return false
}

function onTogglePinRow(rowKey: string): void {
    const current = getRowPinnedPosition(rowKey)
    tableController.pinRow(rowKey, current ? false : 'top')
}

function onDragStartRow(rowKey: string, event: DragEvent): void {
    if (!tableController.canReorder.value) {
        event.preventDefault()
        return
    }
    draggedRowKey.value = rowKey
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/plain', rowKey)
    }
}

async function onDropOnRow(targetKey: string): Promise<void> {
    const sourceKey = draggedRowKey.value
    draggedRowKey.value = null
    if (!sourceKey || sourceKey === targetKey || !tableController.canReorder.value) {
        return
    }
    const currentKeys = tableController.rows.value.map((r) => r._key)
    const fromIdx = currentKeys.indexOf(sourceKey)
    const toIdx = currentKeys.indexOf(targetKey)
    if (fromIdx < 0 || toIdx < 0) {
        return
    }
    const nextKeys = [...currentKeys]
    const [moved] = nextKeys.splice(fromIdx, 1)
    if (moved === undefined) {
        return
    }
    nextKeys.splice(toIdx, 0, moved)
    await tableController.reorderRows(nextKeys, {
        afterKey: toIdx > 0 ? nextKeys[toIdx - 1] ?? null : null,
        beforeKey: toIdx < nextKeys.length - 1 ? nextKeys[toIdx + 1] ?? null : null,
    })
}

const attachmentColumns = computed<ColumnSchema[]>(() =>
    visibleLeafColumns.value
        .map((col) => resolveColumnSchema(col))
        .filter((schema) => schema.component.name === 'tabula:attachment'),
)

function resolveRowDropAttachmentColumn(row: TableRow<TCells>): string | null {
    if (
        attachmentColumns.value.length === 0 ||
        !tableController.endpoints.value.attachments_upload ||
        lockedByOtherKeys.value.has(row._key)
    ) {
        return null
    }
    for (const colSchema of attachmentColumns.value) {
        const rowProps = row._component_props?.[colSchema.key]
        const cellVal = coerceAttachmentCellValue(row.cells[colSchema.key], colSchema.component.props)
        const schemaAllowUpload = rowProps?.['allow_upload'] ?? colSchema.component.props['allow_upload']
        const canUploadCol =
            cellVal !== null
                ? cellVal.can_upload && schemaAllowUpload !== false
                : schemaAllowUpload === true
        if (canUploadCol) {
            return colSchema.key
        }
    }
    return null
}

function onRowDragEnter(row: TableRow<TCells>, event: DragEvent): void {
    if (!hasExternalFileDrag(event)) {
        return
    }
    if (resolveRowDropAttachmentColumn(row) === null) {
        return
    }
    event.preventDefault()
    fileDropRowKey.value = row._key
}

function onRowDragOver(row: TableRow<TCells>, event: DragEvent): void {
    if (hasExternalFileDrag(event)) {
        if (resolveRowDropAttachmentColumn(row) === null) {
            return
        }
        event.preventDefault()
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'copy'
        }
        fileDropRowKey.value = row._key
        return
    }
    if (reorderEnabled.value && tableController.canReorder.value) {
        event.preventDefault()
    }
}

function onRowDragLeave(row: TableRow<TCells>, event: DragEvent): void {
    if (fileDropRowKey.value !== row._key) {
        return
    }
    const targetEl = event.currentTarget
    const related = event.relatedTarget
    if (targetEl instanceof Element && related instanceof Node && targetEl.contains(related)) {
        return
    }
    fileDropRowKey.value = null
}

function onRowDragOverCapture(row: TableRow<TCells>, event: DragEvent): void {
    if (
        fileDropRowKey.value === row._key &&
        hasExternalFileDrag(event) &&
        event.target instanceof Element &&
        event.target.closest('[data-tabula-attachment-drop-active]') !== null
    ) {
        fileDropRowKey.value = null
    }
}

function onRowDropCapture(): void {
    fileDropRowKey.value = null
}

function onRowDrop(row: TableRow<TCells>, event: DragEvent): void {
    if (hasExternalFileDrag(event)) {
        fileDropRowKey.value = null
        const colKey = resolveRowDropAttachmentColumn(row)
        if (colKey === null) {
            return
        }
        event.preventDefault()
        const files = event.dataTransfer?.files
        if (files && files.length > 0) {
            void tableController.uploadAttachments(row._key, colKey, files)
        }
        return
    }
    if (reorderEnabled.value) {
        void onDropOnRow(row._key)
    }
}

function isRowFirst(rowKey: string): boolean {
    return tableController.rows.value[0]?._key === rowKey
}

function isRowLast(rowKey: string): boolean {
    const list = tableController.rows.value
    return list[list.length - 1]?._key === rowKey
}

const EMPTY_KEY_SET: ReadonlySet<string> = new Set()
const EMPTY_LOCK_BADGE_MAP: ReadonlyMap<string, string> = new Map()

function getVisibleLockBadge(row: TableRow<TCells>): string | null {
    if (!tableController.schema.value.lock_config && !row._locked_by) {
        return null
    }
    if (tableController.activeLockKeys.value.has(row._key)) {
        return null
    }
    const lock = tableController.getRowLock(row._key)
    if (!lock) {
        return null
    }
    return translate(tableController.schema.value, plugin.t, 'locks.editing_by', {
        name: lock.name,
    })
}

const lockedByOtherKeys = computed<ReadonlySet<string>>(() => {
    if (tableController.schema.value.lock_config?.block_other_editors !== true) {
        return EMPTY_KEY_SET
    }
    const set = new Set<string>()
    for (const row of bodyRows.value) {
        if (tableController.isRowLockedByOther(row.original)) {
            set.add(row.original._key)
        }
    }
    return set
})

const visibleLockBadges = computed<ReadonlyMap<string, string>>(() => {
    const hasLockConfig = Boolean(tableController.schema.value.lock_config)
    const rows = bodyRows.value
    if (!hasLockConfig) {
        let hasRowLock = false
        for (const row of rows) {
            if (row.original._locked_by) {
                hasRowLock = true
                break
            }
        }
        if (!hasRowLock) {
            return EMPTY_LOCK_BADGE_MAP
        }
    }
    const map = new Map<string, string>()
    for (const row of rows) {
        const badge = getVisibleLockBadge(row.original)
        if (badge !== null) {
            map.set(row.original._key, badge)
        }
    }
    return map
})

function onRowContextMenu(row: TableRow<TCells>, event: MouseEvent): void {
    if (!tableController.schema.value.capabilities.context_menu || event.shiftKey) {
        return
    }
    if (typeof window !== 'undefined') {
        const selectedText = window.getSelection?.()?.toString().trim() ?? ''
        if (selectedText !== '') {
            return
        }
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

const showHeaderFiltersRow = computed(
    () =>
        tableController.schema.value.filter_layout === 'header_row' &&
        tableController.schema.value.filters.length > 0,
)

const filterByColumnKey = computed<Map<string, FilterSchema>>(() => {
    const map = new Map<string, FilterSchema>()
    const leafIds = new Set(visibleLeafColumns.value.map((col) => col.id))
    for (const filter of tableController.schema.value.filters) {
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
    return tableController.schema.value.filters.filter((filter) => !matched.has(filter.key))
})

const hasSummaries = computed(() =>
    visibleLeafColumns.value.some(
        (col) => (tableController.summaries.value[col.id]?.length ?? 0) > 0,
    ),
)

const densityTokens = computed<DensityTokens>(() =>
    resolveDensityTokens(tableController.density.value, isMinimal.value),
)

const densityCellPadding = computed(() => densityTokens.value.cellPadding)
const densityHeaderPadding = computed(() => densityTokens.value.headerPadding)
const densityResizableHeaderEndPadding = computed(
    () => densityTokens.value.resizableHeaderEndPadding,
)
const densityUtilityHeaderPadding = computed(() => densityTokens.value.utilityHeaderPadding)
const densitySelectionHeaderPadding = computed(() => densityTokens.value.selectionHeaderPadding)
const densitySortButtonHeight = computed(() => densityTokens.value.sortButtonHeight)
const densityHeaderFilterPadding = computed(() => densityTokens.value.headerFilterPadding)
const densityUtilityHeaderFilterPadding = computed(() => densityTokens.value.utilityHeaderFilterPadding)
const densitySelectionHeaderFilterPadding = computed(() => densityTokens.value.selectionHeaderFilterPadding)
const densityUnmappedHeaderFilterPadding = computed(() => densityTokens.value.unmappedHeaderFilterPadding)
const densityGroupHeaderPadding = computed(() => densityTokens.value.groupHeaderPadding)
const densityGroupUtilityHeaderPadding = computed(() => densityTokens.value.groupUtilityHeaderPadding)
const densityGroupSelectionHeaderPadding = computed(() => densityTokens.value.groupSelectionHeaderPadding)
const densityUtilityCellPadding = computed(() => densityTokens.value.utilityCellPadding)
const densitySelectionCellPadding = computed(() => densityTokens.value.selectionCellPadding)
const densityUtilityButtonSize = computed(() => densityTokens.value.utilityButtonSize)
const densityDragHandleSize = computed(() => densityTokens.value.dragHandleSize)
const densityRowActionButtonClasses = computed(() => densityTokens.value.rowActionButton)
const densityRowActionGroupGap = computed(() => densityTokens.value.rowActionGroupGap)
const densityRowActionMenuItemPadding = computed(() => densityTokens.value.rowActionMenuItemPadding)
const densityExpandedRowPadding = computed(() => densityTokens.value.expandedRowPadding)
const densitySummaryPadding = computed(() => densityTokens.value.summaryPadding)
const densityUtilitySummaryPadding = computed(() => densityTokens.value.utilitySummaryPadding)
const densitySelectionSummaryPadding = computed(() => densityTokens.value.selectionSummaryPadding)

const cellWrapClass = computed(() => resolveWrapModeClass(tableController.wrapMode.value))

function resolveCellWrapClass(columnKey: string): string {
    const override = tableController.columnWrapModes?.value[columnKey]
    return override ? resolveWrapModeClass(override) : cellWrapClass.value
}

function getHeaderSlot(key: string) {
    return slots[`header-${key}`]
}

function getCellSlot(key: string) {
    return slots[`cell-${key}`]
}

function getSummarySlot(key: string) {
    return slots[`summary-${key}`]
}

function resolveColumnSchema(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): ColumnSchema {
    return column.columnDef.meta?.schema ?? fallbackColumnSchema(column.id)
}

function getColumnWidthStyle(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Record<string, string> | undefined {
    return resolveColumnWidthStyle(column.columnDef.meta?.schema, {
        sizedWidth: tableController.columnSizing.value[column.id],
        lockedWidth: lockedColumnWidths.value[column.id],
        shouldPreserveWidths: shouldPreserveColumnWidths.value,
    })
}

const isResizingAnyColumn = computed(
    () =>
        activeResizeColumnKey.value !== null ||
        Boolean(tableController.table.atoms.columnResizing?.get().isResizingColumn) ||
        visibleLeafColumns.value.some((column) => column.getIsResizing()),
)

const RESIZE_CLEANUP_EVENTS = [
    'mouseup',
    'touchend',
    'touchcancel',
    'pointerup',
    'pointercancel',
] as const
let resizeTrackingAttached = false

function toggleResizeCleanupListeners(action: 'add' | 'remove'): void {
    const method = action === 'add' ? 'addEventListener' : 'removeEventListener'
    if (typeof document !== 'undefined') {
        for (const eventName of RESIZE_CLEANUP_EVENTS) {
            document[method](eventName, clearResizeTracking)
        }
    }
    if (typeof window !== 'undefined') {
        for (const eventName of RESIZE_CLEANUP_EVENTS) {
            window[method](eventName, clearResizeTracking)
        }
        window[method]('blur', clearResizeTracking)
    }
}

function clearResizeTracking(): void {
    activeResizeColumnKey.value = null
    if (!resizeTrackingAttached) {
        return
    }
    resizeTrackingAttached = false
    toggleResizeCleanupListeners('remove')
}

function startResizeTracking(columnKey: string): void {
    activeResizeColumnKey.value = columnKey
    if (resizeTrackingAttached) {
        return
    }
    resizeTrackingAttached = true
    toggleResizeCleanupListeners('add')
}

function onResizeHandlePointerDown(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
): void {
    startResizeTracking(header.column.id)
}

function onResizeHandleMouseDown(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: MouseEvent,
): void {
    startResizeTracking(header.column.id)
    header.getResizeHandler()(event)
}

function onResizeHandleTouchStart(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: TouchEvent,
): void {
    if (event.touches.length > 1) {
        return
    }
    startResizeTracking(header.column.id)
    if (event.touches.length > 0) {
        header.getResizeHandler()(event)
    }
}

function canResizeHeader(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
): boolean {
    if (
        !tableController.schema.value.capabilities.column_resizing ||
        header.isPlaceholder ||
        header.subHeaders.length > 0
    ) {
        return false
    }
    return resolveColumnSchema(header.column).resizable !== false
}

function onResizeHandleKeydown(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: KeyboardEvent,
): void {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        event.stopPropagation()
        tableController.autoFitColumn(header.column.id)
        return
    }
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    const isRtl = tableController.schema.value.dir === 'rtl'
    const step = (event.key === 'ArrowRight' ? 16 : -16) * (isRtl ? -1 : 1)
    const currentWidth =
        tableController.columnSizing.value[header.column.id] ?? header.column.getSize()
    const colDef = header.column.columnDef
    const minSize = typeof colDef.minSize === 'number' ? colDef.minSize : 40
    const maxSize = typeof colDef.maxSize === 'number' ? colDef.maxSize : 1200
    const nextSize = Math.min(maxSize, Math.max(minSize, Math.round(currentWidth + step)))
    tableController.columnSizing.value = {
        ...tableController.columnSizing.value,
        [header.column.id]: nextSize,
    }
}

function canDragColumnHeader(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
): boolean {
    if (
        !tableController.schema.value.capabilities.column_ordering ||
        header.isPlaceholder ||
        header.subHeaders.length > 0
    ) {
        return false
    }
    return resolveColumnSchema(header.column).meta?.['locked'] !== true
}

function canDropOnColumnHeader(
    sourceKey: string,
    targetHeader: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
): boolean {
    if (
        sourceKey === '' ||
        sourceKey === targetHeader.column.id ||
        !canDragColumnHeader(targetHeader)
    ) {
        return false
    }
    const sourceCol = tableController.schema.value.columns.find((col) => col.key === sourceKey)
    if (!sourceCol || sourceCol.meta?.['locked'] === true) {
        return false
    }
    return (
        getColumnPinZone(tableController.columnPinning.value, sourceKey) ===
        getColumnPinZone(tableController.columnPinning.value, targetHeader.column.id)
    )
}

function onColumnDragStart(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: DragEvent,
): void {
    if (isResizingAnyColumn.value || !canDragColumnHeader(header)) {
        event.preventDefault()
        return
    }
    if (
        event.target instanceof Element &&
        event.target.closest('[data-tabula-resize-handle]') !== null
    ) {
        event.preventDefault()
        return
    }
    const handleEl =
        (event.currentTarget instanceof Element
            ? event.currentTarget.closest('[data-tabula-column-drag-handle]')
            : null) ??
        (event.target instanceof Element
            ? event.target.closest('[data-tabula-column-drag-handle]')
            : null)
    if (handleEl === null) {
        event.preventDefault()
        return
    }
    draggedColumnKey.value = header.column.id
    dragOverColumnKey.value = null
    dragOverColumnEdge.value = null
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/x-tabula-column', header.column.id)
        event.dataTransfer.setData('text/plain', header.column.id)
        const headerCell = handleEl.closest('th')
        if (headerCell !== null && typeof event.dataTransfer.setDragImage === 'function') {
            const rect = headerCell.getBoundingClientRect()
            const hasPointerCoords =
                rect.width > 0 &&
                rect.height > 0 &&
                (event.clientX !== 0 || event.clientY !== 0)
            const offsetX = hasPointerCoords
                ? Math.max(0, Math.min(rect.width, Math.round(event.clientX - rect.left)))
                : 12
            const offsetY = hasPointerCoords
                ? Math.max(0, Math.min(rect.height, Math.round(event.clientY - rect.top)))
                : 12
            event.dataTransfer.setDragImage(headerCell, offsetX, offsetY)
        }
    }
}

function onColumnDragOver(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: DragEvent,
): void {
    if (draggedRowKey.value !== null || isResizingAnyColumn.value) {
        return
    }
    const sourceKey =
        draggedColumnKey.value ??
        event.dataTransfer?.getData('text/x-tabula-column') ??
        ''
    if (!canDropOnColumnHeader(sourceKey, header)) {
        if (dragOverColumnKey.value === header.column.id) {
            dragOverColumnKey.value = null
            dragOverColumnEdge.value = null
        }
        return
    }
    event.preventDefault()
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move'
    }
    dragOverColumnKey.value = header.column.id
    const el = event.currentTarget
    if (el instanceof HTMLElement && typeof el.getBoundingClientRect === 'function') {
        const rect = el.getBoundingClientRect()
        if (rect.width > 0) {
            const isRtl = tableController.schema.value.dir === 'rtl'
            const ratio = (event.clientX - rect.left) / rect.width
            const isStartSide = isRtl ? ratio >= 0.5 : ratio < 0.5
            dragOverColumnEdge.value = isStartSide ? 'start' : 'end'
            return
        }
    }
    dragOverColumnEdge.value = 'start'
}

function onColumnDragLeave(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: DragEvent,
): void {
    if (dragOverColumnKey.value !== header.column.id) {
        return
    }
    const el = event.currentTarget
    const related = event.relatedTarget
    if (el instanceof Element && related instanceof Node && el.contains(related)) {
        return
    }
    dragOverColumnKey.value = null
    dragOverColumnEdge.value = null
}

function onColumnDrop(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: DragEvent,
): void {
    if (draggedRowKey.value !== null || isResizingAnyColumn.value) {
        return
    }
    event.preventDefault()
    const sourceKey =
        draggedColumnKey.value ??
        event.dataTransfer?.getData('text/x-tabula-column') ??
        event.dataTransfer?.getData('text/plain') ??
        ''
    draggedColumnKey.value = null
    dragOverColumnKey.value = null
    dragOverColumnEdge.value = null
    if (!canDropOnColumnHeader(sourceKey, header)) {
        return
    }
    tableController.moveColumn(sourceKey, header.column.id)
}

function onColumnDragEnd(): void {
    draggedColumnKey.value = null
    dragOverColumnKey.value = null
    dragOverColumnEdge.value = null
}

function getAriaSort(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.getCanSort()) {
        return undefined
    }
    const sorted = column.getIsSorted()
    if (sorted === 'asc') {
        return 'ascending'
    }
    if (sorted === 'desc') {
        return 'descending'
    }
    return 'none'
}

const scrollContainerRef = useTemplateRef<HTMLDivElement>('scrollContainerEl')
const tableRef = useTemplateRef<HTMLTableElement>('tableEl')
const theadRef = useTemplateRef<HTMLTableSectionElement>('theadEl')
const tfootRef = useTemplateRef<HTMLTableSectionElement>('tfootEl')
const topScrollbarRef = useTemplateRef<HTMLDivElement>('topScrollbarEl')

const virtualBridge = getVirtualGridBridge(tableController)
const isVirtualMode = computed<boolean>(
    () =>
        tableController.schema.value.virtualization?.enabled === true &&
        tableController.schema.value.pagination_mode === 'none' &&
        !isServerGrouped.value &&
        virtualBridge !== undefined,
)
const virtualTotalCount = computed<number>(() =>
    isVirtualMode.value && virtualBridge ? virtualBridge.total.value : 0,
)

const effectiveMaxHeight = computed<string | null>(
    () =>
        normalizeMaxHeight(
            maxHeight !== undefined ? maxHeight : tableController.schema.value.max_height,
        ) ?? (isVirtualMode.value ? '600px' : null),
)

const effectiveTopScrollbar = computed<boolean>(() =>
    topScrollbar !== undefined
        ? topScrollbar
        : tableController.schema.value.top_scrollbar === true,
)

const containerClientWidth = shallowRef(0)
const containerClientHeight = shallowRef(0)
const theadHeight = shallowRef(0)
const tfootHeight = shallowRef(0)
const virtualScrollTop = shallowRef(0)
const tableScrollWidth = shallowRef(0)
const measuredUtilWidths = shallowRef<Record<string, number>>({})
const measuredColumnWidths = shallowRef<Record<string, number>>({})
const lockedUtilWidths = shallowRef<Record<string, number>>({})
const lockedColumnWidths = shallowRef<Record<string, number>>({})

/**
 * Rows may have different, user-changeable heights (density, wrap mode, multi-tag cells, expanded
 * details). `virtualization.row_height` is only a hint for rows that have not been measured yet; the
 * measurement composable replaces it with the average of the first real rows it renders.
 */
const virtualMeasurement = useVirtualMeasurement({
    isActive: () => isVirtualMode.value && virtualBridge?.isVirtualized.value === true,
    getTable: () => tableRef.value,
    fallbackEstimate: () => {
        const configured = tableController.schema.value.virtualization?.row_height
        if (typeof configured === 'number' && Number.isFinite(configured) && configured > 0) {
            return configured
        }
        return (
            VIRTUAL_ROW_HEIGHT_BY_DENSITY[tableController.density.value] ??
            VIRTUAL_ROW_HEIGHT_BY_DENSITY.comfortable
        )
    },
})
const effectiveRowHeight = virtualMeasurement.estimate

const effectiveViewportHeight = computed<number>(() => {
    const raw =
        containerClientHeight.value > 0
            ? containerClientHeight.value
            : (parseNumericPx(effectiveMaxHeight.value) ?? 600)
    return Math.max(effectiveRowHeight.value, raw - theadHeight.value - tfootHeight.value)
})

const EMPTY_VIRTUAL_METRICS: VirtualLayout = {
    physicalHeight: 0,
    scaleFactor: 1,
    scrollScale: 1,
    logicalScrollTop: 0,
    visibleStart: 0,
    visibleEnd: 0,
    renderStart: 0,
    renderEnd: 0,
    topSpacerHeight: 0,
    bottomSpacerHeight: 0,
    anchor: { index: 0, top: 0 },
}

// Anchor of the previous layout (kept for 1:1 scrolling) and the scrollToRow target that must stay
// fully visible while real row heights arrive. Neither is reactive: they are inputs read when the
// layout is recomputed, written only from the layout watcher / explicit scroll commands.
let stickyAnchor: VirtualAnchor | null = null
let preservedAnchorFloat: number | null = null
let lastProgrammaticScrollTop: number | null = null
let wheelSubpixelRemainder = 0
let lastWheelAppliedScrollTop: number | null = null
let lastWheelDirection: -1 | 0 | 1 = 0

function resetWheelTracking(): void {
    wheelSubpixelRemainder = 0
    lastWheelAppliedScrollTop = null
    lastWheelDirection = 0
}
let scrollSyncGen = 0
let pinCorrectionPasses = 0
const virtualPin = shallowRef<{ index: number; scrollTop: number } | null>(null)
let virtualMeasurePasses = 0
let virtualMeasureDeferred = false
let virtualMeasureRafId: number | null = null
let windowResizeRafId: number | null = null

const virtualMetrics = computed<VirtualLayout>(() => {
    if (!isVirtualMode.value || !virtualBridge?.isVirtualized.value) {
        return EMPTY_VIRTUAL_METRICS
    }
    void virtualMeasurement.version.value
    return computeVirtualLayout({
        total: virtualBridge.total.value,
        estimate: effectiveRowHeight.value,
        viewportHeight: effectiveViewportHeight.value,
        scrollTop: virtualScrollTop.value,
        heightOf: virtualMeasurement.heightOf,
        stickyAnchor,
        pinIndex: virtualPin.value?.index ?? null,
    })
})

watch(
    virtualMetrics,
    (layout) => {
        stickyAnchor = layout.anchor
    },
    { flush: 'sync' },
)

// Row geometry changed globally: preserve visible anchor row across the reset + post-measure
// transition, forget measured heights and the estimate, and re-measure after render.
watch(
    () => [
        tableController.density.value,
        tableController.wrapMode.value,
        tableController.columnWrapModes?.value,
        isMinimal.value,
        tableController.schema.value.virtualization?.row_height,
    ],
    () => {
        if (isVirtualMode.value && virtualBridge?.isVirtualized.value) {
            const layout = virtualMetrics.value
            if (layout.scaleFactor === 1) {
                const h = virtualMeasurement.heightOf(layout.visibleStart) ?? effectiveRowHeight.value
                const frac =
                    h > 0
                        ? Math.max(0, Math.min(0.999999, (virtualScrollTop.value - layout.anchor.top) / h))
                        : 0
                preservedAnchorFloat = layout.visibleStart + frac
            } else {
                preservedAnchorFloat =
                    effectiveRowHeight.value > 0 ? layout.logicalScrollTop / effectiveRowHeight.value : 0
            }
            virtualPin.value = null
            virtualMeasurement.invalidate({ resetEstimate: true })
        }
    },
    { flush: 'sync' },
)

const visibleLeafColumnKey = computed(() =>
    visibleLeafColumns.value.map((column) => column.id).join(','),
)
let pendingVirtualInvalidateAfterResize = false

// Column layout changes can make cells wrap differently: drop measured heights, re-measure.
// Defer invalidation while actively drag-resizing a column until drag finishes.
watch(
    [
        visibleLeafColumnKey,
        () => tableController.columnVisibility.value,
        () => tableController.columnOrder.value,
        () => tableController.columnPinning.value,
        () => tableController.columnSizing.value,
    ],
    () => {
        if (!isVirtualMode.value) {
            return
        }
        if (isResizingAnyColumn.value) {
            pendingVirtualInvalidateAfterResize = true
            return
        }
        virtualMeasurement.invalidate()
    },
    { flush: 'sync' },
)

watch(
    isResizingAnyColumn,
    (nextResizing, prevResizing) => {
        if (prevResizing && !nextResizing && pendingVirtualInvalidateAfterResize) {
            pendingVirtualInvalidateAfterResize = false
            if (isVirtualMode.value) {
                virtualMeasurement.invalidate()
            }
        }
    },
    { flush: 'sync' },
)

// Expanded row details or async detail fetches change row unit height: re-measure after DOM update.
watch(
    () => [
        tableController.expandedRowKeys.value,
        tableController.rowDetailsCache.value,
        tableController.loadingDetailKeys.value,
        tableController.detailErrors.value,
    ],
    () => {
        if (isVirtualMode.value) {
            void nextTick(runVirtualMeasurePass)
        }
    },
    { flush: 'post' },
)

// The estimate drives the scrollTop <-> row mapping. When it changes (density, wrap mode, first real
// measurement) keep the same first-visible row at the top by translating the scroll position.
watch(
    effectiveRowHeight,
    (next, previous) => {
        if (!isVirtualMode.value || !virtualBridge?.isVirtualized.value || next === previous) {
            return
        }
        stickyAnchor = null
        const total = virtualBridge.total.value
        const viewportHeight = effectiveViewportHeight.value
        const pin = virtualPin.value
        if (pin !== null && preservedAnchorFloat === null) {
            const nextTop = computeScrollTopForRow({
                index: pin.index,
                total,
                rowHeight: next,
                viewportHeight,
            })
            virtualPin.value = { index: pin.index, scrollTop: nextTop }
            if (Math.abs(nextTop - virtualScrollTop.value) >= 1) {
                applyVirtualScrollTop(nextTop)
            }
            return
        }
        virtualPin.value = null
        let anchorFloat = preservedAnchorFloat
        if (anchorFloat === null) {
            const previousMetrics = computeVirtualMetrics({
                total,
                rowHeight: previous,
                viewportHeight,
                scrollTop: virtualScrollTop.value,
                overscan: 0,
            })
            anchorFloat = previousMetrics.logicalScrollTop / previous
        }
        let nextTop: number | null = null
        if (total * next <= MAX_VIRTUAL_SCROLL_HEIGHT && anchorFloat >= 0 && anchorFloat <= 200) {
            const floorIdx = Math.floor(anchorFloat)
            const frac = anchorFloat - floorIdx
            let sum = 0
            let allMeasured = true
            for (let i = 0; i <= floorIdx && i < total; i++) {
                const h = virtualMeasurement.heightOf(i)
                if (h === undefined) {
                    allMeasured = false
                    break
                }
                sum += i < floorIdx ? h : frac * h
            }
            if (allMeasured) {
                const maxPhysical = Math.max(0, total * next - viewportHeight)
                nextTop = Math.min(maxPhysical, Math.max(0, sum))
            }
        }
        if (nextTop === null) {
            nextTop = computeScrollTopForIndexFloat({
                index: anchorFloat,
                total,
                rowHeight: next,
                viewportHeight,
            })
        }
        if (Math.abs(nextTop - virtualScrollTop.value) >= 1) {
            applyVirtualScrollTop(nextTop)
        }
    },
    { flush: 'sync' },
)

watch(
    () =>
        isVirtualMode.value && virtualBridge?.isVirtualized.value
            ? {
                  visibleStart: virtualMetrics.value.visibleStart,
                  visibleEnd: virtualMetrics.value.visibleEnd,
                  renderStart: virtualMetrics.value.renderStart,
                  renderEnd: virtualMetrics.value.renderEnd,
              }
            : null,
    (nextRange, prevRange) => {
        if (nextRange === null || !virtualBridge) {
            return
        }
        if (
            prevRange &&
            prevRange.visibleStart === nextRange.visibleStart &&
            prevRange.visibleEnd === nextRange.visibleEnd &&
            prevRange.renderStart === nextRange.renderStart &&
            prevRange.renderEnd === nextRange.renderEnd
        ) {
            return
        }
        virtualBridge.syncRange(nextRange)
    },
    { immediate: true, flush: 'sync' },
)

const centerRowByKey = computed(() => {
    const map = new Map<string, Row<ServerTableFeatures, TableRow<TCells>>>()
    for (const row of centerRows.value) {
        map.set(row.original._key, row)
    }
    return map
})

const isInitialEmptyFetching = computed<boolean>(() =>
    isVirtualMode.value
        ? virtualTotalCount.value === 0 &&
          tableController.isFetching.value &&
          !tableController.isLoadingMore.value
        : tableController.isFetching.value &&
          !tableController.isLoadingMore.value &&
          bodyRows.value.length === 0,
)

const showEmptyState = computed<boolean>(() =>
    isVirtualMode.value
        ? virtualTotalCount.value === 0 && !tableController.isFetching.value
        : bodyRows.value.length === 0 && !isInitialEmptyFetching.value,
)

const isRefetchingRows = computed<boolean>(
    () =>
        tableController.isFetching.value &&
        !tableController.isLoadingMore.value &&
        bodyRows.value.length > 0,
)

const inlineSkeletonRows = computed<
    Array<{ key: string; kind: 'empty' | 'append'; index: number }>
>(() => {
    if (isInitialEmptyFetching.value) {
        const count = Math.min(
            Math.max(tableController.queryState.value.per_page || 10, 5),
            15,
        )
        return Array.from({ length: count }, (_, index) => ({
            key: `empty-sk-${index}`,
            kind: 'empty' as const,
            index,
        }))
    }
    if (tableController.isLoadingMore.value) {
        return Array.from({ length: 4 }, (_, index) => ({
            key: `append-sk-${index}`,
            kind: 'append' as const,
            index,
        }))
    }
    return []
})

type DisplayBlock =
    | {
          id: string
          kind: 'spacer'
          position: 'top' | 'bottom'
          height: number
      }
    | {
          id: string
          kind: 'group-header'
          group: TableGroupItem
          depth: number
          path: string
          collapseKey: string
          isCollapsed: boolean
      }
    | {
          id: string
          kind: 'row'
          sectionType: 'top' | 'center' | 'bottom' | 'group'
          row: Row<ServerTableFeatures, TableRow<TCells>>
          virtualIndex?: number | undefined
      }
    | {
          id: string
          kind: 'skeleton'
          skeletonKind: 'empty' | 'append' | 'virtual'
          index: number
      }

const displayBlocks = computed<readonly DisplayBlock[]>(() => {
    const blocks: DisplayBlock[] = []

    if (isVirtualMode.value && virtualBridge) {
        const total = virtualTotalCount.value
        if (total === 0) {
            for (const skRow of inlineSkeletonRows.value) {
                blocks.push({
                    id: skRow.key,
                    kind: 'skeleton',
                    skeletonKind: skRow.kind,
                    index: skRow.index,
                })
            }
            return blocks
        }

        const _v = virtualBridge.cacheVersion.value
        void _v

        for (const row of topPinnedRows.value) {
            blocks.push({
                id: row.id,
                kind: 'row',
                sectionType: 'top',
                row,
            })
        }

        const metrics = virtualMetrics.value
        blocks.push({
            id: '_vspacer_top',
            kind: 'spacer',
            position: 'top',
            height: metrics.topSpacerHeight,
        })

        const rowMap = centerRowByKey.value
        const pinnedKeys = pinnedRowKeySet.value
        const boundedEnd = Math.min(total, metrics.renderEnd)

        for (let index = metrics.renderStart; index < boundedEnd; index++) {
            const loaded = virtualBridge.getLoadedRow(index)
            if (loaded !== undefined) {
                if (pinnedKeys.has(loaded._key)) {
                    continue
                }
                const tanstackRow = rowMap.get(loaded._key)
                if (tanstackRow !== undefined) {
                    blocks.push({
                        id: tanstackRow.id,
                        kind: 'row',
                        sectionType: 'center',
                        row: tanstackRow,
                        virtualIndex: index,
                    })
                    continue
                }
            }
            blocks.push({
                id: `vsk-${index}`,
                kind: 'skeleton',
                skeletonKind: 'virtual',
                index,
            })
        }

        blocks.push({
            id: '_vspacer_bottom',
            kind: 'spacer',
            position: 'bottom',
            height: metrics.bottomSpacerHeight,
        })

        for (const row of bottomPinnedRows.value) {
            blocks.push({
                id: row.id,
                kind: 'row',
                sectionType: 'bottom',
                row,
            })
        }

        return blocks
    }

    for (const section of renderedSections.value) {
        if (section.group) {
            const path = section.path ?? section.group.path ?? section.group.key
            const collapseKey = section.collapseKey ?? section.group.key
            blocks.push({
                id: `grp-${section.id}`,
                kind: 'group-header',
                group: section.group,
                depth: section.depth ?? section.group.depth ?? 0,
                path,
                collapseKey,
                isCollapsed: section.isCollapsed ?? collapsedGroupKeys.value.has(collapseKey),
            })
        }
        for (const row of section.rows) {
            blocks.push({
                id: row.id,
                kind: 'row',
                sectionType: section.sectionType,
                row,
            })
        }
    }

    for (const skRow of inlineSkeletonRows.value) {
        blocks.push({
            id: skRow.key,
            kind: 'skeleton',
            skeletonKind: skRow.kind,
            index: skRow.index,
        })
    }

    return blocks
})

const hasVisibleVirtualSkeletons = computed<boolean>(() =>
    displayBlocks.value.some((block) => block.kind === 'skeleton' && block.skeletonKind === 'virtual'),
)

const shouldPreserveColumnWidths = computed<boolean>(
    () =>
        isInitialEmptyFetching.value ||
        isRefetchingRows.value ||
        tableController.isLoadingMore.value ||
        hasVisibleVirtualSkeletons.value ||
        (isVirtualMode.value &&
            (Object.keys(lockedColumnWidths.value).length > 0 ||
                Object.keys(lockedUtilWidths.value).length > 0)),
)

watch(
    [
        () => tableController.schema.value.name,
        () => tableController.schema.value.schema_version,
        visibleLeafColumnKey,
        () => tableController.density.value,
        () => tableController.wrapMode.value,
        () => tableController.columnWrapModes?.value,
        isMinimal,
    ],
    () => {
        if (Object.keys(lockedColumnWidths.value).length > 0) {
            lockedColumnWidths.value = {}
        }
        if (Object.keys(lockedUtilWidths.value).length > 0) {
            lockedUtilWidths.value = {}
        }
    },
    { flush: 'sync' },
)

let prevTrackedColumnSizing: Record<string, number> = { ...tableController.columnSizing.value }
watch(
    () => tableController.columnSizing.value,
    (nextSizing) => {
        const currentLocked = lockedColumnWidths.value
        if (Object.keys(currentLocked).length === 0) {
            prevTrackedColumnSizing = nextSizing
            return
        }
        let nextLocked: Record<string, number> | null = null
        const allKeys = new Set([
            ...Object.keys(prevTrackedColumnSizing),
            ...Object.keys(nextSizing),
        ])
        for (const key of allKeys) {
            if (prevTrackedColumnSizing[key] !== nextSizing[key] && key in currentLocked) {
                nextLocked ??= { ...currentLocked }
                delete nextLocked[key]
            }
        }
        if (nextLocked !== null) {
            lockedColumnWidths.value = nextLocked
        }
        prevTrackedColumnSizing = nextSizing
    },
    { flush: 'sync' },
)

const hasHorizontalOverflow = computed<boolean>(
    () =>
        effectiveTopScrollbar.value &&
        containerClientWidth.value > 0 &&
        tableScrollWidth.value > containerClientWidth.value,
)

function measureElementWidth(el: Element | null | undefined): number {
    if (!(el instanceof HTMLElement)) {
        return 0
    }
    const rectWidth =
        typeof el.getBoundingClientRect === 'function' ? el.getBoundingClientRect().width : 0
    if (rectWidth > 0) {
        return rectWidth
    }
    return el.offsetWidth > 0 ? el.offsetWidth : 0
}

function measureLayoutMetrics(): void {
    const containerEl = scrollContainerRef.value
    const tableEl = tableRef.value
    const theadEl = theadRef.value
    const tfootEl = tfootRef.value

    const hasRealDataRows = Boolean(tableEl?.querySelector('tbody tr[data-tabula-row]'))
    const isStableLoadedState =
        hasRealDataRows && !isRefetchingRows.value && !isInitialEmptyFetching.value

    let didResetForViewportResize = false
    if (containerEl) {
        const prevContainerClientWidth = containerClientWidth.value
        const nextContainerClientWidth = containerEl.clientWidth
        containerClientWidth.value = nextContainerClientWidth
        containerClientHeight.value = containerEl.clientHeight

        if (
            prevContainerClientWidth > 0 &&
            nextContainerClientWidth > 0 &&
            Math.abs(nextContainerClientWidth - prevContainerClientWidth) > 1 &&
            isStableLoadedState &&
            !tableController.isLoadingMore.value &&
            !hasVisibleVirtualSkeletons.value
        ) {
            if (
                Object.keys(lockedColumnWidths.value).length > 0 ||
                Object.keys(lockedUtilWidths.value).length > 0
            ) {
                lockedColumnWidths.value = {}
                lockedUtilWidths.value = {}
                didResetForViewportResize = true
                void nextTick(measureLayoutMetrics)
            }
        }
    }
    if (tableEl || containerEl) {
        tableScrollWidth.value = Math.max(
            tableEl?.scrollWidth ?? 0,
            containerEl?.scrollWidth ?? 0,
        )
    }

    if (theadEl) {
        const theadRectH =
            typeof theadEl.getBoundingClientRect === 'function'
                ? theadEl.getBoundingClientRect().height
                : 0
        theadHeight.value = theadRectH > 0 ? theadRectH : theadEl.offsetHeight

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

        if (isStableLoadedState && !didResetForViewportResize) {
            const nextLockedUtils: Record<string, number> = isVirtualMode.value
                ? { ...lockedUtilWidths.value }
                : {}
            for (const [key, w] of Object.entries(nextUtils)) {
                const ceiled = Math.ceil(w)
                nextLockedUtils[key] = isVirtualMode.value
                    ? Math.max(nextLockedUtils[key] ?? 0, ceiled)
                    : ceiled
            }
            if (!shallowEqualNumberRecords(lockedUtilWidths.value, nextLockedUtils)) {
                lockedUtilWidths.value = nextLockedUtils
            }

            const sizing = tableController.columnSizing.value
            const nextLockedCols: Record<string, number> = isVirtualMode.value
                ? { ...lockedColumnWidths.value }
                : {}
            for (const key of Object.keys(nextLockedCols)) {
                if (sizing[key] !== undefined) {
                    delete nextLockedCols[key]
                }
            }
            for (const [key, w] of Object.entries(nextCols)) {
                if (sizing[key] !== undefined) {
                    continue
                }
                const ceiled = Math.ceil(w)
                nextLockedCols[key] = isVirtualMode.value
                    ? Math.max(nextLockedCols[key] ?? 0, ceiled)
                    : ceiled
            }
            if (!shallowEqualNumberRecords(lockedColumnWidths.value, nextLockedCols)) {
                lockedColumnWidths.value = nextLockedCols
            }
        }
    } else {
        theadHeight.value = 0
    }

    if (tfootEl) {
        const tfootRectH =
            typeof tfootEl.getBoundingClientRect === 'function'
                ? tfootEl.getBoundingClientRect().height
                : 0
        tfootHeight.value = tfootRectH > 0 ? tfootRectH : tfootEl.offsetHeight
    } else {
        tfootHeight.value = 0
    }
}

let layoutResizeObserver: ResizeObserver | null = null

function disconnectLayoutObserver(): void {
    layoutResizeObserver?.disconnect()
    layoutResizeObserver = null
}

watch(
    [
        scrollContainerRef,
        tableRef,
        theadRef,
        tfootRef,
        visibleLeafColumnKey,
        () => tableController.schema.value.name,
        () => tableController.schema.value.schema_version,
        () => tableController.columnPinning.value,
        isMinimal,
        effectiveTopScrollbar,
        effectiveMaxHeight,
        isVirtualMode,
        reorderEnabled,
        rowPinningEnabled,
        selectionEnabled,
        expandingEnabled,
        rowActionsEnabled,
    ],
    () => {
        measureLayoutMetrics()
        disconnectLayoutObserver()
        if (typeof ResizeObserver === 'undefined') {
            return
        }
        const targets: Element[] = []
        if (scrollContainerRef.value) targets.push(scrollContainerRef.value)
        if (tableRef.value) targets.push(tableRef.value)
        if (tfootRef.value) targets.push(tfootRef.value)
        if (theadRef.value) {
            targets.push(theadRef.value)
            for (const el of theadRef.value.querySelectorAll(
                'th[data-tabula-pin-util], th[data-tabula-col-header]',
            )) {
                targets.push(el)
            }
        }
        if (targets.length === 0) {
            return
        }
        layoutResizeObserver = new ResizeObserver(() => {
            measureLayoutMetrics()
        })
        for (const target of targets) {
            layoutResizeObserver.observe(target)
        }
    },
    { flush: 'post', immediate: true },
)

watch(
    [
        isInitialEmptyFetching,
        isRefetchingRows,
        hasVisibleVirtualSkeletons,
        () => tableController.isLoadingMore.value,
        () => bodyRows.value.length,
        () => tableController.density.value,
        () => tableController.wrapMode.value,
        () => tableController.columnWrapModes?.value,
    ],
    () => {
        measureLayoutMetrics()
    },
    { flush: 'post' },
)

// Measure rendered virtual rows after every render (a pass that changes heights re-renders the
// spacers before paint, so this converges within a few passes; the cap is a safety net).
function executeVirtualMeasurePass(): void {
    const containerEl = scrollContainerRef.value
    const prevVersion = virtualMeasurement.version.value
    const scrollTopAtStart = virtualScrollTop.value
    const topBeforeMeasure = containerEl ? Math.max(0, containerEl.scrollTop) : 0
    const hadPendingScrollRaf = virtualScrollRafId !== null
    virtualMeasurement.measure()
    const didMeasureChange = virtualMeasurement.version.value !== prevVersion
    // If measure() updated `estimate`, the sync estimate watcher already translated virtualScrollTop
    // to preserve the anchor row; keep that translated offset rather than the stale pre-measure one.
    const intendedTop =
        virtualScrollTop.value !== scrollTopAtStart
            ? virtualScrollTop.value
            : hadPendingScrollRaf
              ? topBeforeMeasure
              : scrollTopAtStart
    if (containerEl && didMeasureChange && Math.abs(containerEl.scrollTop - intendedTop) > 1) {
        applyVirtualScrollTop(intendedTop, { clampToDomMaxScroll: true })
    }
    correctPinnedScrollPosition()
}

function runVirtualMeasurePass(): void {
    if (!isVirtualMode.value) {
        return
    }
    if (typeof requestAnimationFrame !== 'function') {
        executeVirtualMeasurePass()
        return
    }
    if (virtualMeasurePasses >= 6) {
        virtualMeasureDeferred = true
        if (virtualMeasureRafId === null) {
            virtualMeasureRafId = requestAnimationFrame(() => {
                virtualMeasureRafId = null
                virtualMeasurePasses = 0
                if (virtualMeasureDeferred) {
                    virtualMeasureDeferred = false
                    executeVirtualMeasurePass()
                }
            })
        }
        return
    }
    virtualMeasurePasses++
    if (virtualMeasureRafId === null) {
        virtualMeasureRafId = requestAnimationFrame(() => {
            virtualMeasureRafId = null
            virtualMeasurePasses = 0
            if (virtualMeasureDeferred) {
                virtualMeasureDeferred = false
                executeVirtualMeasurePass()
            }
        })
    }
    executeVirtualMeasurePass()
}

const runtimeBridge = getServerTableRuntimeBridge(tableController)

const isRangeSelectionEnabled = computed<boolean>(
    () => tableController.schema.value.capabilities.range_selection === true,
)
const isFillHandleEnabled = computed<boolean>(
    () =>
        tableController.schema.value.capabilities.fill_handle === true &&
        tableController.schema.value.capabilities.batch_cell_editing === true,
)
const isFindReplaceEnabled = computed<boolean>(
    () => tableController.schema.value.capabilities.find_replace === true,
)
const isSpreadsheetEditingEnabled = computed<boolean>(
    () =>
        isRangeSelectionEnabled.value ||
        isFillHandleEnabled.value ||
        tableController.schema.value.capabilities.multi_cell_paste === true ||
        tableController.schema.value.capabilities.find_replace_edit === true,
)

const visibleRenderedRows = computed<readonly TableRow<TCells>[]>(() => {
    const out: TableRow<TCells>[] = []
    for (const block of displayBlocks.value) {
        if (block.kind === 'row') {
            out.push(block.row.original)
        }
    }
    return out
})

const visibleRenderedRowKeys = computed<readonly string[]>(() =>
    visibleRenderedRows.value.map((row) => row._key),
)

const visibleColumnKeys = computed<readonly string[]>(() =>
    visibleLeafColumns.value.map((col) => col.id),
)

const visibleColumnSchemas = computed<readonly ColumnSchema[]>(() =>
    visibleLeafColumns.value.map(
        (col) => columnRenderMeta.value.get(col.id)?.schema ?? resolveColumnSchema(col),
    ),
)

function isOverlayActive(): boolean {
    return (
        tableController.isCommandPaletteOpen.value ||
        tableController.activeDrawerRowKey.value !== null ||
        tableController.pendingActionDialog.value !== null ||
        tableController.pendingInteractionConfirm.value !== null ||
        tableController.managedModal.value !== null ||
        tableController.merge?.isOpen.value === true ||
        tableController.breakGlass.pendingRequest.value !== null ||
        tableController.changeHistory.activeRowKey.value !== null ||
        tableController.attachmentDrawer.value !== null ||
        tableController.hygiene?.isDrawerOpen.value === true ||
        tableController.ai?.actionProposal.value !== null
    )
}

const activeRangeSelection: UseGridRangeSelectionReturn =
    rangeSelection ??
    useGridRangeSelection({
        rowKeys: visibleRenderedRowKeys,
        colKeys: visibleColumnKeys,
        enabled: isRangeSelectionEnabled,
        dir: computed(() => (tableController.schema.value.dir === 'rtl' ? 'rtl' : 'ltr')),
        isOverlayActive,
        registerKeydownDelegate: runtimeBridge?.registerKeydownDelegate,
    })

const activeSpreadsheetEditing: UseSpreadsheetEditingReturn =
    spreadsheetEditing ??
    useSpreadsheetEditing({
        schema: tableController.schema,
        rows: visibleRenderedRows,
        columns: visibleColumnSchemas,
        rangeSelection: activeRangeSelection,
        dirtyCells: tableController.dirtyCells,
        lockedByOtherKeys,
        toggleBatchEditMode: tableController.toggleBatchEditMode,
        stageCellChange: tableController.stageCellChange,
        revertCellChange: tableController.revertCellChange,
        formatters: plugin.formatters,
        pluginTranslator: plugin.t,
        onNotify: (message, tone) => {
            runtimeBridge?.pushActionToast(message, tone)
        },
        registerKeydownDelegate: runtimeBridge?.registerKeydownDelegate,
        isOverlayActive,
    })

const activeFindReplace: UseGridFindReplaceReturn =
    findReplace ??
    useGridFindReplace({
        schema: tableController.schema,
        rows: visibleRenderedRows,
        columns: visibleColumnSchemas,
        dirtyCells: tableController.dirtyCells,
        activeRange: activeRangeSelection.activeRange,
        lockedByOtherKeys,
        stageSpreadsheetMutations: activeSpreadsheetEditing.stageSpreadsheetMutations,
        enabled: () => isFindReplaceEnabled.value,
        formatters: plugin.formatters,
        pluginTranslator: plugin.t,
        onNotify: (message, tone) => {
            runtimeBridge?.pushActionToast(message, tone)
        },
        registerKeydownDelegate: runtimeBridge?.registerKeydownDelegate,
        isOverlayActive,
    })

defineExpose({
    scrollContainerEl: scrollContainerRef,
    rangeSelection: activeRangeSelection,
    spreadsheetEditing: activeSpreadsheetEditing,
    findReplace: activeFindReplace,
    visibleRenderedRows,
})

const fillPreviewRowSet = computed<ReadonlySet<string>>(() => {
    const range = activeSpreadsheetEditing.fillPreviewRange.value
    return range ? new Set(range.rowKeys) : EMPTY_KEY_SET
})

const fillPreviewColSet = computed<ReadonlySet<string>>(() => {
    const range = activeSpreadsheetEditing.fillPreviewRange.value
    return range ? new Set(range.colKeys) : EMPTY_KEY_SET
})

const findMatchCellKeys = computed<ReadonlySet<string>>(() => {
    if (!isFindReplaceEnabled.value) {
        return EMPTY_KEY_SET
    }
    const matches = activeFindReplace.matches.value
    if (matches.length === 0) {
        return EMPTY_KEY_SET
    }
    const set = new Set<string>()
    for (const match of matches) {
        set.add(gridCellCoordKey(match.rowKey, match.colKey))
    }
    return set
})

const activeFindMatchKey = computed<string | null>(() => {
    if (!isFindReplaceEnabled.value) {
        return null
    }
    const match = activeFindReplace.activeMatch.value
    return match ? gridCellCoordKey(match.rowKey, match.colKey) : null
})

function isCellSelected(rowKey: string, colKey: string): boolean {
    return isRangeSelectionEnabled.value && activeRangeSelection.isCellInRange(rowKey, colKey)
}

function isCellActive(rowKey: string, colKey: string): boolean {
    if (!isRangeSelectionEnabled.value) {
        return false
    }
    const focus = activeRangeSelection.focus.value
    if (focus !== null) {
        return focus.rowKey === rowKey && focus.colKey === colKey
    }
    return activeRangeSelection.isAnchorCell(rowKey, colKey)
}

function isCellFillPreview(rowKey: string, colKey: string): boolean {
    return fillPreviewRowSet.value.has(rowKey) && fillPreviewColSet.value.has(colKey)
}

const activeRangeBounds = computed<{
    rowCount: number
    colCount: number
    topRowKey: string
    bottomRowKey: string
    startColKey: string
    endColKey: string
    isRtl: boolean
} | null>(() => {
    if (!isRangeSelectionEnabled.value) {
        return null
    }
    const range = activeRangeSelection.activeRange.value
    if (!range || range.rowKeys.length === 0 || range.colKeys.length === 0) {
        return null
    }
    const topRowKey = range.rowKeys[0]
    const bottomRowKey = range.rowKeys[range.rowKeys.length - 1]
    const startColKey = range.colKeys[0]
    const endColKey = range.colKeys[range.colKeys.length - 1]
    if (!topRowKey || !bottomRowKey || !startColKey || !endColKey) {
        return null
    }
    return {
        rowCount: range.rowKeys.length,
        colCount: range.colKeys.length,
        topRowKey,
        bottomRowKey,
        startColKey,
        endColKey,
        isRtl: tableController.schema.value.dir === 'rtl',
    }
})

function getSpreadsheetCellStyle(
    rowKey: string,
    colKey: string,
): Record<string, string> | undefined {
    const bounds = activeRangeBounds.value
    if (!bounds || (bounds.rowCount <= 1 && bounds.colCount <= 1)) {
        return undefined
    }
    if (!isCellSelected(rowKey, colKey)) {
        return undefined
    }
    const shadows: string[] = []
    if (isCellActive(rowKey, colKey)) {
        shadows.push('inset 0 0 0 2px var(--color-tabula-accent)')
    } else {
        if (rowKey === bounds.topRowKey) {
            shadows.push('inset 0 2px 0 0 var(--color-tabula-accent)')
        }
        if (rowKey === bounds.bottomRowKey) {
            shadows.push('inset 0 -2px 0 0 var(--color-tabula-accent)')
        }
        if (colKey === bounds.startColKey) {
            shadows.push(
                bounds.isRtl
                    ? 'inset -2px 0 0 0 var(--color-tabula-accent)'
                    : 'inset 2px 0 0 0 var(--color-tabula-accent)',
            )
        }
        if (colKey === bounds.endColKey) {
            shadows.push(
                bounds.isRtl
                    ? 'inset 2px 0 0 0 var(--color-tabula-accent)'
                    : 'inset -2px 0 0 0 var(--color-tabula-accent)',
            )
        }
    }
    if (shadows.length === 0) {
        return undefined
    }
    return { boxShadow: shadows.join(', ') }
}

function isCellFindMatch(rowKey: string, colKey: string): boolean {
    const matches = findMatchCellKeys.value
    if (matches.size === 0) {
        return false
    }
    return matches.has(gridCellCoordKey(rowKey, colKey))
}

function isCellFindActive(rowKey: string, colKey: string): boolean {
    const activeKey = activeFindMatchKey.value
    if (activeKey === null) {
        return false
    }
    return activeKey === gridCellCoordKey(rowKey, colKey)
}

function shouldShowFillHandle(rowKey: string, colKey: string): boolean {
    return (
        isFillHandleEnabled.value &&
        isRangeSelectionEnabled.value &&
        activeRangeSelection.isRangeBottomRight(rowKey, colKey)
    )
}

function getSpreadsheetCellClasses(rowKey: string, colKey: string): string {
    const hasFindActive = activeFindMatchKey.value !== null
    const hasFindMatches = findMatchCellKeys.value.size > 0
    const hasRange = isRangeSelectionEnabled.value && activeRangeSelection.activeRange.value !== null
    const hasFillPreview = activeSpreadsheetEditing.fillPreviewRange.value !== null
    if (!hasFindActive && !hasFindMatches && !hasRange && !hasFillPreview) {
        return ''
    }
    const parts: string[] = []
    if (hasFindActive && isCellFindActive(rowKey, colKey)) {
        parts.push(
            'bg-amber-200/85 ring-2 ring-inset ring-amber-500 forced-colors:outline-2 forced-colors:-outline-offset-2 forced-colors:outline-[Highlight] dark:bg-amber-800/55 dark:ring-amber-400',
        )
    } else if (hasFindMatches && isCellFindMatch(rowKey, colKey)) {
        parts.push('bg-amber-100/70 dark:bg-amber-900/35')
    } else if (hasRange && isCellActive(rowKey, colKey)) {
        parts.push(
            'bg-tabula-accent/15 ring-2 ring-inset ring-tabula-accent forced-colors:outline-2 forced-colors:-outline-offset-2 forced-colors:outline-[Highlight]',
        )
    } else if (hasRange && isCellSelected(rowKey, colKey)) {
        parts.push(
            'bg-tabula-accent/15 forced-colors:outline-2 forced-colors:-outline-offset-2 forced-colors:outline-[Highlight]',
        )
    }
    if (hasFillPreview && isCellFillPreview(rowKey, colKey)) {
        parts.push('bg-tabula-accent/5 outline-1 outline-dashed -outline-offset-1 outline-tabula-accent/75')
    }
    return parts.join(' ')
}

const INTERACTIVE_CELL_TARGET_SELECTOR = [
    'input',
    'textarea',
    'select',
    'button',
    'a[href]',
    '[contenteditable="true"]',
    '[data-tabula-fill-handle]',
    '[data-tabula-fill-menu]',
    '[data-tabula-stop-row-click]',
    '[data-tabula-resize-handle]',
    '[data-tabula-drag-handle]',
    '[data-tabula-column-drag-handle]',
    '[data-tabula-editable-trigger]',
    '[role="checkbox"]',
    '[role="switch"]',
].join(', ')

const isFillMenuOpen = shallowRef(false)
let fillDragMoved = false

let pointerEnterRafId: number | null = null
let pendingPointerEnter: { kind: 'range' | 'fill'; rowKey: string; colKey: string } | null = null
let pointerEnterCleanupAttached = false

function detachPointerEnterFlushListeners(): void {
    if (!pointerEnterCleanupAttached || typeof window === 'undefined') {
        return
    }
    window.removeEventListener('pointerup', flushPendingPointerEnter, true)
    window.removeEventListener('pointercancel', cancelPendingPointerEnter, true)
    pointerEnterCleanupAttached = false
}

function applyPointerEnter(kind: 'range' | 'fill', rowKey: string, colKey: string): void {
    if (kind === 'fill') {
        if (activeSpreadsheetEditing.isDraggingFill.value) {
            activeSpreadsheetEditing.onCellFillHover({ rowKey, colKey })
        }
    } else if (isRangeSelectionEnabled.value && activeRangeSelection.isDragging.value) {
        activeRangeSelection.onCellPointerEnter({ rowKey, colKey })
    }
}

function flushPendingPointerEnter(): void {
    if (pointerEnterRafId !== null) {
        if (typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(pointerEnterRafId)
        }
        pointerEnterRafId = null
    }
    detachPointerEnterFlushListeners()
    const pending = pendingPointerEnter
    pendingPointerEnter = null
    if (!pending) {
        return
    }
    applyPointerEnter(pending.kind, pending.rowKey, pending.colKey)
}

function cancelPendingPointerEnter(): void {
    if (pointerEnterRafId !== null) {
        if (typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(pointerEnterRafId)
        }
        pointerEnterRafId = null
    }
    detachPointerEnterFlushListeners()
    pendingPointerEnter = null
}

function queuePointerEnter(kind: 'range' | 'fill', rowKey: string, colKey: string): void {
    if (typeof requestAnimationFrame !== 'function') {
        applyPointerEnter(kind, rowKey, colKey)
        return
    }
    if (pointerEnterRafId === null) {
        // Leading-edge update gives instant feedback on the first cell crossed, then throttles subsequent hovers to one per frame.
        applyPointerEnter(kind, rowKey, colKey)
        pendingPointerEnter = null
        if (!pointerEnterCleanupAttached && typeof window !== 'undefined') {
            // Capture phase runs before composable bubble-phase pointerup so the final hovered cell is never lost.
            window.addEventListener('pointerup', flushPendingPointerEnter, true)
            window.addEventListener('pointercancel', cancelPendingPointerEnter, true)
            pointerEnterCleanupAttached = true
        }
        let rafFiredSync = false
        const scheduledId = requestAnimationFrame(() => {
            rafFiredSync = true
            flushPendingPointerEnter()
        })
        if (!rafFiredSync) {
            pointerEnterRafId = scheduledId
        }
        return
    }
    pendingPointerEnter = { kind, rowKey, colKey }
}

function invokeFillDirection(direction: 'down' | 'right'): boolean {
    const candidate = activeSpreadsheetEditing as UseSpreadsheetEditingReturn & {
        fillDownActiveRange?: (() => unknown) | undefined
        fillRightActiveRange?: (() => unknown) | undefined
    }
    const fn = direction === 'down' ? candidate.fillDownActiveRange : candidate.fillRightActiveRange
    if (typeof fn === 'function') {
        fn()
        return true
    }
    return false
}

function onFillHandlePointerDown(event: PointerEvent): void {
    cancelPendingPointerEnter()
    fillDragMoved = false
    activeSpreadsheetEditing.onFillHandlePointerDown(event)
}

function focusFillHandleButton(): void {
    void nextTick(() => {
        scrollContainerRef.value?.querySelector<HTMLElement>('[data-tabula-fill-handle]')?.focus()
    })
}

function onFillHandleClick(): void {
    if (fillDragMoved) {
        fillDragMoved = false
        return
    }
    if (!isFillHandleEnabled.value || activeRangeSelection.activeRange.value === null) {
        isFillMenuOpen.value = false
        return
    }
    isFillMenuOpen.value = !isFillMenuOpen.value
    if (isFillMenuOpen.value) {
        void nextTick(() => {
            scrollContainerRef.value
                ?.querySelector<HTMLElement>('[data-tabula-fill-menu] [role="menuitem"]')
                ?.focus()
        })
    }
}

function onFillHandleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' || event.key === ' ') {
        fillDragMoved = false
    }
    handleMenuTriggerKeydown(event, {
        isOpen: isFillMenuOpen.value,
        open: () => {
            isFillMenuOpen.value = true
        },
        close: () => {
            isFillMenuOpen.value = false
        },
        waitForRender: nextTick,
        stopPropagationOnNav: true,
    })
}

function handleFillMenuKeydown(event: KeyboardEvent): void {
    handleMenuKeydown(event, {
        closeMenu: () => {
            isFillMenuOpen.value = false
        },
        triggerSelector: '[data-tabula-fill-handle]',
        stopPropagationOnNav: true,
    })
}

function onFillAction(direction: 'down' | 'right'): void {
    isFillMenuOpen.value = false
    invokeFillDirection(direction)
    focusFillHandleButton()
}

watch(
    () => activeRangeSelection.activeRange.value,
    () => {
        if (isFillMenuOpen.value) {
            isFillMenuOpen.value = false
        }
    },
)

function resolveFocusedCellCoord(target: EventTarget | null): GridCellCoord | null {
    if (target instanceof Element) {
        const cellEl = target.closest<HTMLElement>('td[data-tabula-cell]')
        const rowEl = cellEl?.closest<HTMLElement>('tr[data-tabula-row]')
        const colKey = cellEl?.getAttribute('data-tabula-cell')
        const rowKey = rowEl?.getAttribute('data-tabula-row')
        if (rowKey && colKey) {
            return { rowKey, colKey }
        }
    }
    const focusedRowKey = tableController.focusedRowKey.value
    const firstCol = visibleColumnKeys.value[0]
    if (focusedRowKey && firstCol && visibleRenderedRowKeys.value.includes(focusedRowKey)) {
        return { rowKey: focusedRowKey, colKey: firstCol }
    }
    const firstRow = visibleRenderedRowKeys.value[0]
    if (
        target === scrollContainerRef.value &&
        firstRow !== undefined &&
        firstCol !== undefined
    ) {
        return { rowKey: firstRow, colKey: firstCol }
    }
    return null
}

const unregisterSpreadsheetKeydown = runtimeBridge?.registerKeydownDelegate(
    (event) => {
        if (
            isOverlayActive() ||
            isFillMenuOpen.value ||
            openRowActionsMenuKey.value !== null ||
            openRowGroupKey.value !== null ||
            openColMenuKey.value !== null ||
            isTypingTarget(event.target)
        ) {
            return
        }

        const isMod = event.ctrlKey || event.metaKey
        if (isMod && !event.shiftKey && !event.altKey) {
            const lowerKey = event.key.toLowerCase()
            if (
                isFillHandleEnabled.value &&
                activeRangeSelection.activeRange.value !== null &&
                (lowerKey === 'd' || lowerKey === 'r')
            ) {
                event.preventDefault()
                invokeFillDirection(lowerKey === 'd' ? 'down' : 'right')
                return true
            }
            return
        }

        if (
            !isRangeSelectionEnabled.value ||
            !event.shiftKey ||
            isMod ||
            event.altKey ||
            activeRangeSelection.anchor.value !== null
        ) {
            return
        }

        const isRtl = tableController.schema.value.dir === 'rtl'
        let dRow = 0
        let dCol = 0
        if (event.key === 'ArrowDown') {
            dRow = 1
        } else if (event.key === 'ArrowUp') {
            dRow = -1
        } else if (event.key === 'ArrowRight') {
            dCol = isRtl ? -1 : 1
        } else if (event.key === 'ArrowLeft') {
            dCol = isRtl ? 1 : -1
        } else {
            return
        }

        const coord = resolveFocusedCellCoord(event.target)
        if (!coord) {
            return
        }
        event.preventDefault()
        activeRangeSelection.selectCell(coord)
        activeRangeSelection.moveFocus(dRow, dCol, true)
        return true
    },
    { priority: 55, allowWithoutKeyboardNav: true },
)

function onGridCellPointerDown(event: PointerEvent, rowKey: string, colKey: string): void {
    if (!isRangeSelectionEnabled.value || isResizingAnyColumn.value) {
        return
    }
    cancelPendingPointerEnter()
    const target = event.target
    const isInteractiveControl =
        target instanceof Element &&
        target.closest(INTERACTIVE_CELL_TARGET_SELECTOR) !== null
    if (!isInteractiveControl && event.button === 0) {
        scrollContainerRef.value?.focus({ preventScroll: true })
    }
    activeRangeSelection.onCellPointerDown(event, { rowKey, colKey })
}

function onGridCellPointerEnter(rowKey: string, colKey: string): void {
    if (activeSpreadsheetEditing.isDraggingFill.value) {
        fillDragMoved = true
        isFillMenuOpen.value = false
        queuePointerEnter('fill', rowKey, colKey)
        return
    }
    if (isRangeSelectionEnabled.value && activeRangeSelection.isDragging.value) {
        queuePointerEnter('range', rowKey, colKey)
    }
}

function onScrollContainerCopy(event: ClipboardEvent): void {
    if (!isRangeSelectionEnabled.value || event.defaultPrevented || isOverlayActive()) {
        return
    }
    activeSpreadsheetEditing.handleCopyEvent(event)
}

function onScrollContainerPaste(event: ClipboardEvent): void {
    if (!isSpreadsheetEditingEnabled.value || event.defaultPrevented || isOverlayActive()) {
        return
    }
    activeSpreadsheetEditing.handlePasteEvent(event)
}

function shouldHandleDocumentClipboardEvent(event: ClipboardEvent): boolean {
    if (event.defaultPrevented || isOverlayActive() || isTypingTarget(event.target)) {
        return false
    }
    if (activeRangeSelection.anchor.value === null) {
        return false
    }
    const container = scrollContainerRef.value
    if (!container) {
        return false
    }
    const target = event.target
    if (target instanceof Node && container.contains(target)) {
        return true
    }
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    return activeEl instanceof Node && container.contains(activeEl)
}

function onDocumentPointerDown(event: PointerEvent): void {
    if (activeRangeSelection.anchor.value === null || isOverlayActive()) {
        return
    }
    const container = scrollContainerRef.value
    const target = event.target
    if (!container || !(target instanceof Node)) {
        return
    }
    if (container.contains(target)) {
        return
    }
    if (target instanceof Element) {
        const sameTableRoot = container.closest('[data-tabula-table]')
        if (
            sameTableRoot !== null &&
            sameTableRoot.contains(target) &&
            target.closest(
                '[data-tabula-find-replace-bar], [data-tabula-fill-menu], [data-tabula-toolbar], [data-tabula-bulk-bar]',
            ) !== null
        ) {
            return
        }
    }
    activeRangeSelection.clearRange()
}

function onDocumentCopy(event: ClipboardEvent): void {
    if (!isRangeSelectionEnabled.value || !shouldHandleDocumentClipboardEvent(event)) {
        return
    }
    activeSpreadsheetEditing.handleCopyEvent(event)
}

function onDocumentPaste(event: ClipboardEvent): void {
    if (!isSpreadsheetEditingEnabled.value || !shouldHandleDocumentClipboardEvent(event)) {
        return
    }
    activeSpreadsheetEditing.handlePasteEvent(event)
}

const spreadsheetStatusAnnouncement = shallowRef('')

const rangeStatusAnnouncement = computed<string>(() => {
    const candidate = activeRangeSelection as UseGridRangeSelectionReturn & {
        rangeStatusText?: ComputedRef<string> | Readonly<Ref<string>> | undefined
    }
    if (candidate.rangeStatusText !== undefined) {
        return candidate.rangeStatusText.value
    }
    const range = activeRangeSelection.activeRange.value
    if (!range || range.cellCount <= 0) {
        return ''
    }
    return `${range.rowKeys.length} × ${range.colKeys.length} cells selected (${range.cellCount})`
})

watch(rangeStatusAnnouncement, (text) => {
    if (isRangeSelectionEnabled.value) {
        spreadsheetStatusAnnouncement.value = text
    }
})

if ('statusMessage' in activeSpreadsheetEditing) {
    watch(
        (activeSpreadsheetEditing as UseSpreadsheetEditingExtendedReturn).statusMessage,
        (msg) => {
            if (msg !== '') {
                spreadsheetStatusAnnouncement.value = msg
            }
        },
    )
}

if ('statusMessage' in activeFindReplace) {
    watch(
        (activeFindReplace as UseGridFindReplaceExtendedReturn).statusMessage,
        (msg) => {
            if (msg !== '') {
                spreadsheetStatusAnnouncement.value = msg
            }
        },
    )
}

const largePasteCancelRef = useTemplateRef<HTMLButtonElement>('largePasteCancelEl')
const largePasteMessageId = useId()

const largePasteConfirmMessage = computed<string>(() => {
    const pending = activeSpreadsheetEditing.pendingLargePaste.value
    if (!pending) {
        return ''
    }
    const base = translate(
        tableController.schema.value,
        plugin.t,
        'spreadsheet.large_paste_confirm',
        { count: pending.cellCount, rows: pending.rowCount },
    )
    return pending.skippedCount > 0 ? `${base} (${pending.skippedCount} skipped)` : base
})

watch(
    () => activeSpreadsheetEditing.pendingLargePaste.value !== null,
    async (open) => {
        if (!open) {
            return
        }
        await nextTick()
        largePasteCancelRef.value?.focus()
    },
)

function onCancelPendingPaste(): void {
    activeSpreadsheetEditing.cancelPendingPaste()
    void nextTick(() => {
        scrollContainerRef.value?.focus({ preventScroll: true })
    })
}

function onConfirmPendingPaste(): void {
    activeSpreadsheetEditing.confirmPendingPaste()
    void nextTick(() => {
        scrollContainerRef.value?.focus({ preventScroll: true })
    })
}

watch(
    () =>
        activeFindReplace.isOpen.value && isFindReplaceEnabled.value
            ? activeFindReplace.activeMatch.value
            : null,
    (match) => {
        if (!match) {
            return
        }
        const container = scrollContainerRef.value
        if (!container) {
            return
        }
        const selector = `tr[data-tabula-row="${escapeSelectorAttr(match.rowKey)}"] td[data-tabula-cell="${escapeSelectorAttr(match.colKey)}"]`
        const cellEl = container.querySelector<HTMLElement>(selector)
        if (cellEl && typeof cellEl.scrollIntoView === 'function') {
            cellEl.scrollIntoView({ block: 'nearest', inline: 'nearest' })
        }
    },
    { flush: 'post' },
)

const showHygieneRowBadges = computed<boolean>(() => {
    const schema = tableController.schema.value
    return (
        schema.hygiene?.show_row_badges === true &&
        (schema.capabilities.data_hygiene === true ||
            schema.capabilities.duplicate_detection === true)
    )
})

const canOpenHygieneDrawer = computed<boolean>(
    () => tableController.hygiene?.isEnabled.value === true,
)

function getRowHygieneBadge(row: TableRow<TCells>): TableRowHygieneMeta | null {
    if (!showHygieneRowBadges.value) {
        return null
    }
    const meta = row._hygiene
    if (!meta) {
        return null
    }
    if (meta.issue_count <= 0 && !meta.duplicate_cluster_key) {
        return null
    }
    return meta
}

function getRowHygieneLabel(meta: TableRowHygieneMeta): string {
    const parts: string[] = []
    if (meta.issue_count > 0) {
        parts.push(`${meta.issue_count} ${meta.issue_count === 1 ? 'issue' : 'issues'}`)
    }
    if (meta.duplicate_cluster_key) {
        parts.push('duplicate candidate')
    }
    return parts.join(', ')
}

function getRowHygieneTooltip(meta: TableRowHygieneMeta): string {
    const label = getRowHygieneLabel(meta)
    const messages = meta.issues
        .map((issue) => issue.message?.trim())
        .filter((msg): msg is string => Boolean(msg))
    return messages.length > 0 ? `${label}: ${messages.join('; ')}` : label
}

function getRowHygieneClasses(severity: HygieneSeverity): string {
    if (severity === 'error') {
        return 'border-red-300 bg-red-50 text-red-700 hover:bg-red-100 dark:border-red-800 dark:bg-red-950/60 dark:text-red-300 dark:hover:bg-red-950/80'
    }
    if (severity === 'warning') {
        return 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200 dark:hover:bg-amber-950/80'
    }
    return 'border-sky-300 bg-sky-50 text-sky-700 hover:bg-sky-100 dark:border-sky-800 dark:bg-sky-950/50 dark:text-sky-300 dark:hover:bg-sky-950/80'
}

function getRowHygieneIcon(meta: TableRowHygieneMeta): Component {
    if (meta.issue_count === 0 && meta.duplicate_cluster_key) {
        return gitMergeIcon.value
    }
    return meta.severity === 'info' ? infoIcon.value : alertCircleIcon.value
}

function onOpenRowHygiene(meta: TableRowHygieneMeta): void {
    if (!canOpenHygieneDrawer.value) {
        return
    }
    const targetTab: HygieneTab =
        meta.issue_count > 0 ? 'issues' : meta.duplicate_cluster_key ? 'duplicates' : 'all'
    void tableController.hygiene.openDrawer(targetTab)
}

interface MeasureInputSnapshot {
    displayBlocks: typeof displayBlocks.value
    rows: typeof tableController.rows.value
    visibleCols: typeof visibleLeafColumns.value
    dirtyCells: typeof tableController.dirtyCells.value
    density: typeof tableController.density.value
    wrapMode: typeof tableController.wrapMode.value
    columnWrapModes: Readonly<Record<string, unknown>> | undefined
    refetching: boolean
    loadingMore: boolean
    skeletons: boolean
    renderStart: number
    renderEnd: number
    anchor: GridCellCoord | null
    focus: GridCellCoord | null
    activeRange: NormalizedGridCellRange | null
    fillPreview: NormalizedGridCellRange | null
    findActive: string | null
    findMatches: ReadonlySet<string>
}

let prevMeasureInputs: MeasureInputSnapshot | null = null

function snapshotMeasureInputs(): MeasureInputSnapshot {
    return {
        displayBlocks: displayBlocks.value,
        rows: tableController.rows.value,
        visibleCols: visibleLeafColumns.value,
        dirtyCells: tableController.dirtyCells.value,
        density: tableController.density.value,
        wrapMode: tableController.wrapMode.value,
        columnWrapModes: tableController.columnWrapModes?.value,
        refetching: isRefetchingRows.value,
        loadingMore: tableController.isLoadingMore.value,
        skeletons: hasVisibleVirtualSkeletons.value,
        renderStart: virtualMetrics.value.renderStart,
        renderEnd: virtualMetrics.value.renderEnd,
        anchor: activeRangeSelection.anchor.value,
        focus: activeRangeSelection.focus.value,
        activeRange: activeRangeSelection.activeRange.value,
        fillPreview: activeSpreadsheetEditing.fillPreviewRange.value,
        findActive: activeFindMatchKey.value,
        findMatches: findMatchCellKeys.value,
    }
}

function onGridUpdated(): void {
    const next = snapshotMeasureInputs()
    const prev = prevMeasureInputs
    prevMeasureInputs = next
    if (prev !== null) {
        const layoutChanged =
            prev.displayBlocks !== next.displayBlocks ||
            prev.rows !== next.rows ||
            prev.visibleCols !== next.visibleCols ||
            prev.dirtyCells !== next.dirtyCells ||
            prev.density !== next.density ||
            prev.wrapMode !== next.wrapMode ||
            prev.columnWrapModes !== next.columnWrapModes ||
            prev.refetching !== next.refetching ||
            prev.loadingMore !== next.loadingMore ||
            prev.skeletons !== next.skeletons ||
            prev.renderStart !== next.renderStart ||
            prev.renderEnd !== next.renderEnd
        const selectionOnlyChanged =
            prev.anchor !== next.anchor ||
            prev.focus !== next.focus ||
            prev.activeRange !== next.activeRange ||
            prev.fillPreview !== next.fillPreview ||
            prev.findActive !== next.findActive ||
            prev.findMatches !== next.findMatches
        if (!layoutChanged && selectionOnlyChanged) {
            return
        }
    }
    runVirtualMeasurePass()
}

onMounted(() => {
    measureLayoutMetrics()
    prevMeasureInputs = snapshotMeasureInputs()
    runVirtualMeasurePass()
    if (typeof window !== 'undefined') {
        window.addEventListener('resize', onWindowResize, { passive: true })
    }
    if (typeof document !== 'undefined') {
        document.addEventListener('pointerdown', onDocumentPointerDown)
        document.addEventListener('copy', onDocumentCopy)
        document.addEventListener('paste', onDocumentPaste)
    }
})

onUpdated(onGridUpdated)

function onWindowResize(): void {
    measureLayoutMetrics()
    if (!isVirtualMode.value) {
        return
    }
    if (typeof requestAnimationFrame !== 'function') {
        virtualMeasurement.remeasure()
        return
    }
    if (windowResizeRafId !== null) {
        return
    }
    windowResizeRafId = requestAnimationFrame(() => {
        windowResizeRafId = null
        if (isVirtualMode.value) {
            virtualMeasurement.remeasure()
        }
    })
}

let syncingSource: 'top' | 'container' | null = null
let syncRafId: number | null = null
let virtualScrollRafId: number | null = null

function cancelVirtualScrollRaf(): void {
    if (virtualScrollRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(virtualScrollRafId)
        virtualScrollRafId = null
    }
}

function getVirtualRowBounds(index: number): { top: number; bottom: number } | null {
    const layout = virtualMetrics.value
    if (index < layout.renderStart || index >= layout.renderEnd) {
        return null
    }
    const est = effectiveRowHeight.value
    let top = layout.topSpacerHeight
    for (let i = layout.renderStart; i < index; i++) {
        const measured = virtualMeasurement.heightOf(i)
        top += measured !== undefined && Number.isFinite(measured) && measured > 0 ? measured : est
    }
    const targetMeasured = virtualMeasurement.heightOf(index)
    const height =
        targetMeasured !== undefined && Number.isFinite(targetMeasured) && targetMeasured > 0
            ? targetMeasured
            : est
    return { top, bottom: top + height }
}

function isVirtualRowFullyVisible(index: number): boolean {
    const bounds = getVirtualRowBounds(index)
    if (!bounds) {
        return false
    }
    const scrollTop = virtualScrollTop.value
    const viewport = effectiveViewportHeight.value
    return (
        (bounds.top >= scrollTop - 0.5 && bounds.bottom <= scrollTop + viewport + 0.5) ||
        (bounds.top <= scrollTop + 0.5 && bounds.bottom >= scrollTop + viewport - 0.5)
    )
}

function correctPinnedScrollPosition(): void {
    const pin = virtualPin.value
    if (!pin || !isVirtualMode.value || !virtualBridge?.isVirtualized.value) {
        return
    }
    if (pinCorrectionPasses >= 4) {
        return
    }
    const layout = virtualMetrics.value
    const scrollTop = virtualScrollTop.value
    const viewport = effectiveViewportHeight.value
    const est = effectiveRowHeight.value
    const bounds = getVirtualRowBounds(pin.index)

    let delta = 0
    if (bounds === null) {
        delta = (pin.index - layout.visibleStart) * est
    } else if (bounds.top < scrollTop - 0.5) {
        delta = bounds.top - scrollTop
    } else if (bounds.bottom > scrollTop + viewport + 0.5) {
        const rowHeight = bounds.bottom - bounds.top
        delta = rowHeight >= viewport ? bounds.top - scrollTop : bounds.bottom - (scrollTop + viewport)
    } else {
        return
    }

    const maxPhysical = Math.max(0, layout.physicalHeight - viewport)
    const step = layout.scaleFactor > 1 ? delta / layout.scaleFactor : delta
    const signedStep = step < 0 ? Math.min(-1, Math.floor(step)) : Math.max(1, Math.ceil(step))
    const nextTop = Math.min(maxPhysical, Math.max(0, scrollTop + signedStep))
    if (Math.abs(nextTop - scrollTop) < 0.5) {
        return
    }
    pinCorrectionPasses++
    virtualPin.value = { index: pin.index, scrollTop: nextTop }
    applyVirtualScrollTop(nextTop)
}

function flushVirtualScroll(): void {
    virtualScrollRafId = null
    const containerEl = scrollContainerRef.value
    if (!containerEl || !isVirtualMode.value) {
        return
    }
    const nextTop = Math.max(0, containerEl.scrollTop)
    if (lastProgrammaticScrollTop !== null && Math.abs(nextTop - lastProgrammaticScrollTop) <= 1) {
        lastProgrammaticScrollTop = null
        return
    }
    lastProgrammaticScrollTop = null
    resetWheelTracking()
    preservedAnchorFloat = null
    const pin = virtualPin.value
    if (pin !== null && Math.abs(nextTop - pin.scrollTop) > 2) {
        virtualPin.value = null
    }
    if (nextTop !== virtualScrollTop.value) {
        virtualScrollTop.value = nextTop
    }
}

function applyVirtualScrollTop(
    nextScrollTop: number,
    options: { clampToDomMaxScroll?: boolean } = {},
): void {
    resetWheelTracking()
    const clamped = Math.max(0, nextScrollTop)
    lastProgrammaticScrollTop = clamped
    virtualScrollTop.value = clamped
    const containerEl = scrollContainerRef.value
    if (!containerEl) {
        return
    }
    containerEl.scrollTop = clamped
    const gen = ++scrollSyncGen
    if (Math.abs(containerEl.scrollTop - clamped) > 1) {
        void nextTick(() => {
            const targetEl = scrollContainerRef.value
            if (gen !== scrollSyncGen || !targetEl) {
                return
            }
            const resolvedTop = options.clampToDomMaxScroll
                ? Math.min(clamped, Math.max(0, targetEl.scrollHeight - targetEl.clientHeight))
                : clamped
            lastProgrammaticScrollTop = resolvedTop
            virtualScrollTop.value = resolvedTop
            targetEl.scrollTop = resolvedTop
        })
    }
}

function scrollToVirtualRow(index: number): void {
    if (!virtualBridge) {
        return
    }
    resetWheelTracking()
    const nextTop = computeScrollTopForRow({
        index,
        total: virtualBridge.total.value,
        rowHeight: effectiveRowHeight.value,
        viewportHeight: effectiveViewportHeight.value,
    })
    cancelVirtualScrollRaf()
    stickyAnchor = null
    preservedAnchorFloat = null
    pinCorrectionPasses = 0
    virtualPin.value = { index, scrollTop: nextTop }
    applyVirtualScrollTop(nextTop)
    const layout = virtualMetrics.value
    virtualBridge.syncRange({
        visibleStart: layout.visibleStart,
        visibleEnd: layout.visibleEnd,
        renderStart: layout.renderStart,
        renderEnd: layout.renderEnd,
    })
    void nextTick(correctPinnedScrollPosition)
}

function revealVirtualRow(index: number): void {
    if (!virtualBridge) {
        return
    }
    resetWheelTracking()
    if (isVirtualRowFullyVisible(index)) {
        return
    }
    const layout = virtualMetrics.value
    const bounds = getVirtualRowBounds(index)
    if (bounds !== null && layout.scaleFactor === 1) {
        const scrollTop = virtualScrollTop.value
        const viewport = effectiveViewportHeight.value
        const maxPhysical = Math.max(0, layout.physicalHeight - viewport)
        let delta = 0
        if (bounds.top < scrollTop - 0.5) {
            delta = bounds.top - scrollTop
        } else if (bounds.bottom > scrollTop + viewport + 0.5) {
            const rowHeight = bounds.bottom - bounds.top
            delta = rowHeight >= viewport ? bounds.top - scrollTop : bounds.bottom - (scrollTop + viewport)
        }
        if (delta !== 0) {
            const nextTop = Math.min(maxPhysical, Math.max(0, scrollTop + delta))
            cancelVirtualScrollRaf()
            preservedAnchorFloat = null
            pinCorrectionPasses = 0
            virtualPin.value = { index, scrollTop: nextTop }
            applyVirtualScrollTop(nextTop)
            const updated = virtualMetrics.value
            virtualBridge.syncRange({
                visibleStart: updated.visibleStart,
                visibleEnd: updated.visibleEnd,
                renderStart: updated.renderStart,
                renderEnd: updated.renderEnd,
            })
            void nextTick(correctPinnedScrollPosition)
            return
        }
    }
    scrollToVirtualRow(index)
}

function resetVirtualScroll(): void {
    cancelVirtualScrollRaf()
    resetWheelTracking()
    stickyAnchor = null
    virtualPin.value = null
    preservedAnchorFloat = null
    pinCorrectionPasses = 0
    applyVirtualScrollTop(0)
    virtualMeasurement.invalidate({ resetEstimate: true })
}

const unregisterVirtualScroller = virtualBridge?.registerScroller({
    scrollToRow: scrollToVirtualRow,
    resetScroll: resetVirtualScroll,
    remeasure: () => virtualMeasurement.remeasure(),
    invalidateMeasurement: (invalidateOptions) => virtualMeasurement.invalidate(invalidateOptions),
    isRowFullyVisible: isVirtualRowFullyVisible,
    revealRow: revealVirtualRow,
})

function scheduleSyncReset(): void {
    if (typeof requestAnimationFrame !== 'function') {
        syncingSource = null
        return
    }
    if (syncRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(syncRafId)
    }
    syncRafId = requestAnimationFrame(() => {
        syncingSource = null
        syncRafId = null
    })
}

function onTopScrollbarScroll(): void {
    const topEl = topScrollbarRef.value
    const containerEl = scrollContainerRef.value
    if (!topEl || !containerEl) {
        return
    }
    const nextLeft = topEl.scrollLeft
    if (syncingSource === 'container' && Math.abs(containerEl.scrollLeft - nextLeft) < 1) {
        return
    }
    syncingSource = 'top'
    if (Math.abs(containerEl.scrollLeft - nextLeft) >= 1) {
        containerEl.scrollLeft = nextLeft
    }
    scheduleSyncReset()
}

function canElementConsumeVerticalWheel(el: HTMLElement, deltaY: number): boolean {
    const maxScroll = el.scrollHeight - el.clientHeight
    if (!Number.isFinite(maxScroll) || maxScroll <= 0.5) {
        return false
    }
    const computedOverflowY =
        typeof window !== 'undefined' && typeof window.getComputedStyle === 'function'
            ? window.getComputedStyle(el).overflowY
            : ''
    const overflowY = computedOverflowY || el.style.overflowY
    const isVerticallyScrollable =
        overflowY === 'auto' ||
        overflowY === 'scroll' ||
        overflowY === 'overlay' ||
        (el.tagName === 'TEXTAREA' && overflowY !== 'hidden' && overflowY !== 'clip')
    if (!isVerticallyScrollable) {
        return false
    }
    return (
        (deltaY < 0 && el.scrollTop > 0.5) ||
        (deltaY > 0 && el.scrollTop < maxScroll - 0.5)
    )
}

function hasScrollableVerticalDescendant(
    target: EventTarget | null,
    containerEl: HTMLElement,
    deltaY: number,
): boolean {
    let node: Element | null =
        target instanceof Element
            ? target
            : target instanceof Node
              ? target.parentElement
              : null

    while (node && node !== containerEl) {
        if (node instanceof HTMLElement && canElementConsumeVerticalWheel(node, deltaY)) {
            return true
        }
        node = node.parentElement
    }
    return false
}

function onScrollContainerWheel(event: WheelEvent): void {
    if (!isVirtualMode.value || !virtualBridge?.isVirtualized.value) {
        return
    }
    if (event.defaultPrevented || event.ctrlKey || event.metaKey) {
        return
    }
    if (
        !Number.isFinite(event.deltaY) ||
        event.deltaY === 0 ||
        (Number.isFinite(event.deltaX) && Math.abs(event.deltaY) < Math.abs(event.deltaX))
    ) {
        return
    }
    const containerEl = scrollContainerRef.value
    if (!containerEl) {
        return
    }
    const layout = virtualMetrics.value
    if (layout.scrollScale <= 1) {
        return
    }
    if (hasScrollableVerticalDescendant(event.target, containerEl, event.deltaY)) {
        return
    }

    const logicalDeltaY = normalizeWheelDeltaY(
        event.deltaY,
        event.deltaMode,
        effectiveViewportHeight.value,
    )
    if (logicalDeltaY === 0) {
        return
    }

    const currentScrollTop = Math.max(0, containerEl.scrollTop)
    if (
        lastWheelAppliedScrollTop !== null &&
        Math.abs(currentScrollTop - lastWheelAppliedScrollTop) > 1
    ) {
        resetWheelTracking()
    }

    const direction: -1 | 1 = logicalDeltaY > 0 ? 1 : -1
    const directionReversed = lastWheelDirection !== 0 && direction !== lastWheelDirection
    if (directionReversed) {
        wheelSubpixelRemainder = 0
    }

    const domMaxScroll = containerEl.scrollHeight - containerEl.clientHeight
    const maxPhysical =
        domMaxScroll > 0
            ? domMaxScroll
            : Math.max(0, layout.physicalHeight - effectiveViewportHeight.value)

    const step = computeScaledWheelStep({
        currentScrollTop,
        maxPhysicalScrollTop: maxPhysical,
        logicalDeltaY,
        scaleFactor: layout.scrollScale,
        remainder: wheelSubpixelRemainder,
        directionReversed,
    })

    if (!step.handled) {
        wheelSubpixelRemainder = 0
        lastWheelDirection = 0
        return
    }

    event.preventDefault()
    virtualPin.value = null
    preservedAnchorFloat = null
    cancelVirtualScrollRaf()
    scrollSyncGen++
    lastProgrammaticScrollTop = step.nextScrollTop
    virtualScrollTop.value = step.nextScrollTop
    containerEl.scrollTop = step.nextScrollTop
    const appliedTop = Math.max(0, containerEl.scrollTop)
    wheelSubpixelRemainder =
        step.nextScrollTop <= 0 || step.nextScrollTop >= maxPhysical
            ? 0
            : step.nextScrollTop - appliedTop
    lastWheelAppliedScrollTop = appliedTop
    lastWheelDirection = direction
}

function onScrollContainerScroll(): void {
    const containerEl = scrollContainerRef.value
    if (containerEl && isVirtualMode.value) {
        if (typeof requestAnimationFrame !== 'function') {
            flushVirtualScroll()
        } else if (virtualScrollRafId === null) {
            virtualScrollRafId = requestAnimationFrame(flushVirtualScroll)
        }
    }

    const topEl = topScrollbarRef.value
    if (!topEl || !containerEl) {
        return
    }
    const nextLeft = containerEl.scrollLeft
    if (syncingSource === 'top' && Math.abs(topEl.scrollLeft - nextLeft) < 1) {
        return
    }
    syncingSource = 'container'
    if (Math.abs(topEl.scrollLeft - nextLeft) >= 1) {
        topEl.scrollLeft = nextLeft
    }
    scheduleSyncReset()
}

watch(
    topScrollbarRef,
    (topEl) => {
        if (topEl && scrollContainerRef.value && topEl.scrollLeft !== scrollContainerRef.value.scrollLeft) {
            syncingSource = 'container'
            topEl.scrollLeft = scrollContainerRef.value.scrollLeft
            scheduleSyncReset()
        }
    },
    { flush: 'post' },
)

function resolvePinnedColumnWidth(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): number {
    return resolvePinnedColumnWidthPx(column.columnDef.meta?.schema, {
        measuredWidth: measuredColumnWidths.value[column.id],
        sizedWidth: tableController.columnSizing.value[column.id],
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
            reorder: reorderEnabled.value,
            rowPinning: rowPinningEnabled.value,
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

function getPinnedStyle(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Record<string, string> | undefined {
    return getPinnedColumnOffsetStyle(column.getIsPinned(), column.id, pinnedLayout.value)
}

function getLeafCellStyle(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Record<string, string> | undefined {
    const widthStyle = getColumnWidthStyle(column)
    const pinnedStyle = getPinnedStyle(column)
    if (!widthStyle && !pinnedStyle) {
        return undefined
    }
    return {
        ...(widthStyle ?? {}),
        ...(pinnedStyle ?? {}),
    }
}

const headerBottomBorderClass = computed<string>(() =>
    isMinimal.value ? 'border-b border-tabula-border/50' : 'border-b border-tabula-border',
)

function getLockedUtilWidthStyle(
    key: LeadingUtilKey | 'rowActions',
): Record<string, string> | undefined {
    if (!shouldPreserveColumnWidths.value) {
        return undefined
    }
    const locked = lockedUtilWidths.value[key]
    if (typeof locked !== 'number' || locked <= 0) {
        return undefined
    }
    return { width: `${locked}px`, minWidth: `${locked}px` }
}

function getLeadingUtilityStyle(key: LeadingUtilKey): Record<string, string> | undefined {
    const widthStyle = getLockedUtilWidthStyle(key)
    const offset = pinnedLayout.value.leadingOffsets[key]
    const pinnedStyle = offset !== undefined ? { insetInlineStart: `${offset}px` } : undefined
    if (!widthStyle && !pinnedStyle) {
        return undefined
    }
    return {
        ...(widthStyle ?? {}),
        ...(pinnedStyle ?? {}),
    }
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
    const widthStyle = getLockedUtilWidthStyle('rowActions')
    const offset = pinnedLayout.value.rowActionsOffset
    const pinnedStyle = offset !== null ? { insetInlineEnd: `${offset}px` } : undefined
    if (!widthStyle && !pinnedStyle) {
        return undefined
    }
    return {
        ...(widthStyle ?? {}),
        ...(pinnedStyle ?? {}),
    }
}

function isRowActionsMenuOpen(rowKey: string): boolean {
    return (
        openRowActionsMenuKey.value === rowKey ||
        (openRowGroupKey.value !== null && openRowGroupKey.value.startsWith(`${rowKey}:`))
    )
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

function onHeaderSortClick(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: MouseEvent,
): void {
    tableController.toggleSort(header.column.id, event.shiftKey)
}

function getSortPriorityBadge(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): number | null {
    if (tableController.queryState.value.sort.length <= 1) {
        return null
    }
    const index = column.getSortIndex()
    return index >= 0 ? index + 1 : null
}

function buildCellProps(
    cell: Cell<ServerTableFeatures, TableRow<TCells>, unknown>,
    schemaOverride?: ColumnSchema,
) {
    return buildRowCellProps(
        tableController,
        cell.row.original,
        schemaOverride ??
            columnRenderMeta.value.get(cell.column.id)?.schema ??
            resolveColumnSchema(cell.column),
        cell.getValue(),
    )
}

interface ColumnRenderMeta {
    schema: ColumnSchema
    component: Component | null
    leafStyle: Record<string, string> | undefined
    pinEdge: 'start' | 'end' | undefined
    isPinned: boolean
    alignClass: string
    theadPinClass: string
    theadFilterPinClass: string
    tbodyGroupPinClass: string
    tbodyPinClass: string
    tfootPinClass: string
}

const columnRenderMeta = computed<Map<string, ColumnRenderMeta>>(() => {
    const map = new Map<string, ColumnRenderMeta>()
    for (const col of visibleLeafColumns.value) {
        const schema = resolveColumnSchema(col)
        map.set(col.id, {
            schema,
            component: tableController.resolveCellComponent(schema),
            leafStyle: getLeafCellStyle(col),
            pinEdge: getPinEdgeAttr(col),
            isPinned: col.getIsPinned() !== false,
            alignClass: alignmentClass(col.columnDef.meta?.align),
            theadPinClass: col.getIsPinned() ? getPinnedClass(col, 'thead') : 'relative',
            theadFilterPinClass: getPinnedClass(col, 'thead-filter'),
            tbodyGroupPinClass: getPinnedClass(col, 'tbody-group'),
            tbodyPinClass: getPinnedClass(col, 'tbody'),
            tfootPinClass: getPinnedClass(col, 'tfoot'),
        })
    }
    return map
})

interface UtilityRenderMeta {
    leadingStyles: Record<LeadingUtilKey, Record<string, string> | undefined>
    leadingPinClasses: Record<PinnedSection, Record<LeadingUtilKey, string>>
    isLeadingPinned: Record<LeadingUtilKey, boolean>
    rowActionsStyle: Record<string, string> | undefined
    rowActionsPinClasses: Record<PinnedSection, string>
    isRowActionsPinned: boolean
    rowActionsTbodyMenuOpenPinClass: string
}

type RowFirstCellKind = 'reorder' | 'rowPinning' | 'selection' | 'expanding' | 'data' | 'rowActions'

const firstVisibleRowCellKind = computed<RowFirstCellKind>(() => {
    if (reorderEnabled.value) return 'reorder'
    if (rowPinningEnabled.value) return 'rowPinning'
    if (selectionEnabled.value) return 'selection'
    if (expandingEnabled.value) return 'expanding'
    if (visibleLeafColumns.value.length > 0) return 'data'
    return 'rowActions'
})

const utilityRenderMeta = computed<UtilityRenderMeta>(() => {
    const buildLeadingPinClasses = (section: PinnedSection): Record<LeadingUtilKey, string> => ({
        reorder: getLeadingUtilityPinnedClass('reorder', section),
        rowPinning: getLeadingUtilityPinnedClass('rowPinning', section),
        selection: getLeadingUtilityPinnedClass('selection', section),
        expanding: getLeadingUtilityPinnedClass('expanding', section),
    })
    const tbodyLeadingPinClasses = buildLeadingPinClasses('tbody')
    const tbodyRowActionsPinClass = getRowActionsPinnedClass('tbody')
    return {
        leadingStyles: {
            reorder: getLeadingUtilityStyle('reorder'),
            rowPinning: getLeadingUtilityStyle('rowPinning'),
            selection: getLeadingUtilityStyle('selection'),
            expanding: getLeadingUtilityStyle('expanding'),
        },
        leadingPinClasses: {
            thead: buildLeadingPinClasses('thead'),
            'thead-filter': buildLeadingPinClasses('thead-filter'),
            'tbody-group': buildLeadingPinClasses('tbody-group'),
            tbody: tbodyLeadingPinClasses,
            tfoot: buildLeadingPinClasses('tfoot'),
        },
        isLeadingPinned: {
            reorder: tbodyLeadingPinClasses.reorder !== '',
            rowPinning: tbodyLeadingPinClasses.rowPinning !== '',
            selection: tbodyLeadingPinClasses.selection !== '',
            expanding: tbodyLeadingPinClasses.expanding !== '',
        },
        rowActionsStyle: getRowActionsStyle(),
        rowActionsPinClasses: {
            thead: getRowActionsPinnedClass('thead'),
            'thead-filter': getRowActionsPinnedClass('thead-filter'),
            'tbody-group': getRowActionsPinnedClass('tbody-group'),
            tbody: tbodyRowActionsPinClass,
            tfoot: getRowActionsPinnedClass('tfoot'),
        },
        isRowActionsPinned: tbodyRowActionsPinClass !== '',
        rowActionsTbodyMenuOpenPinClass: getRowActionsPinnedClass('tbody', true),
    }
})

function getRowToneClass(row: TableRow<TCells>): string {
    return row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : ''
}

function getRowFlashType(rowKey: string): 'added' | 'updated' | undefined {
    if (tableController.recentlyAddedKeys.value.has(rowKey)) {
        return 'added'
    }
    if (tableController.recentlyUpdatedKeys.value.has(rowKey)) {
        return 'updated'
    }
    return undefined
}

function getCellToneClass(row: TableRow<TCells>, columnKey: string): string {
    const tone = row._cell_meta?.[columnKey]?.tone
    return tone ? CELL_TONE_CLASSES[tone] ?? '' : ''
}

function getRowFormatting(rowKey: string): ResolvedFormattingStyle | null {
    return tableController.evaluatedFormatting.value.get(rowKey)?.row ?? null
}

const hasAnyEvaluatedFormatting = computed<boolean>(
    () => tableController.evaluatedFormatting.value.size > 0,
)

function getRowFormatRulesAttr(rowKey: string): string | undefined {
    if (!hasAnyEvaluatedFormatting.value) {
        return undefined
    }
    const matched = getRowFormatting(rowKey)?.matchedRuleIds
    return matched && matched.length > 0 ? matched.join(',') : undefined
}

function getRowSurfaceClass(
    row: TableRow<TCells>,
    sectionType: RenderedRowSection['sectionType'],
): string {
    const isTopOrBottom = sectionType === 'top' || sectionType === 'bottom'
    const rowFmt = hasAnyEvaluatedFormatting.value ? getRowFormatting(row._key) : null
    if (rowFmt !== null) {
        // Under border-separate, <tr> ignores borders; border_start renders on the row's first visible cell.
        // Top/bottom sticky rows keep opaque bg-tabula-surface on <tr> and apply row tint on <td>s.
        return resolveFormattingSurfaceClasses(rowFmt, 'row', {
            includeBorderStart: false,
            includeBackground: !isTopOrBottom,
        })
    }
    if (isTopOrBottom) {
        return row._tone === 'muted' ? ROW_TONE_CLASSES.muted : ''
    }
    return getRowToneClass(row)
}

function getRowBackgroundLayerClass(row: TableRow<TCells>): string {
    const rowFmt = hasAnyEvaluatedFormatting.value ? getRowFormatting(row._key) : null
    if (rowFmt !== null) {
        return resolveFormattingSurfaceClasses(rowFmt, 'row', {
            includeBorderStart: false,
            includeTypography: false,
        })
    }
    if (row._tone && row._tone !== 'muted') {
        return ROW_TONE_CLASSES[row._tone] ?? ''
    }
    return ''
}

function getRowBorderStartClass(row: TableRow<TCells>): string {
    if (!hasAnyEvaluatedFormatting.value) {
        return ''
    }
    const rowFmt = getRowFormatting(row._key)
    return rowFmt !== null ? resolveFormattingRowBorderStartClass(rowFmt) : ''
}

function getPinnedRowFormatLayerClass(
    row: TableRow<TCells>,
    isPinned: boolean,
    isFirstVisible: boolean,
): string {
    if (!isPinned || (!hasAnyEvaluatedFormatting.value && !row._tone)) {
        return ''
    }
    const bgClass = getRowBackgroundLayerClass(row)
    const borderClass = isFirstVisible ? getRowBorderStartClass(row) : ''
    if (bgClass && borderClass) {
        return `${bgClass} ${borderClass}`
    }
    return bgClass || borderClass
}

function getUnpinnedUtilityRowFormatClass(
    row: TableRow<TCells>,
    sectionType: RenderedRowSection['sectionType'],
    isPinned: boolean,
    isFirstVisible: boolean,
): string {
    if (isPinned || (!hasAnyEvaluatedFormatting.value && !row._tone)) {
        return ''
    }
    const bgClass =
        sectionType === 'top' || sectionType === 'bottom'
            ? getRowBackgroundLayerClass(row)
            : ''
    const borderClass = isFirstVisible ? getRowBorderStartClass(row) : ''
    if (bgClass && borderClass) {
        return `${bgClass} ${borderClass}`
    }
    return bgClass || borderClass
}

function getCellFormatting(rowKey: string, columnKey: string): ResolvedFormattingStyle | null {
    return tableController.evaluatedFormatting.value.get(rowKey)?.cells.get(columnKey) ?? null
}

function getCellFormatRulesAttr(rowKey: string, columnKey: string): string | undefined {
    if (!hasAnyEvaluatedFormatting.value) {
        return undefined
    }
    const matched = getCellFormatting(rowKey, columnKey)?.matchedRuleIds
    return matched && matched.length > 0 ? matched.join(',') : undefined
}

function getCellSurfaceClass(row: TableRow<TCells>, columnKey: string): string {
    const cellFmt = hasAnyEvaluatedFormatting.value ? getCellFormatting(row._key, columnKey) : null
    if (cellFmt !== null) {
        return resolveFormattingSurfaceClasses(cellFmt, 'cell')
    }
    return getCellToneClass(row, columnKey)
}

function getUnpinnedDataCellFormattingClass(
    row: TableRow<TCells>,
    columnKey: string,
    sectionType: RenderedRowSection['sectionType'],
    isPinned: boolean,
    isFirstVisible: boolean,
): string {
    if (isPinned) {
        return ''
    }
    const hasFormatting = hasAnyEvaluatedFormatting.value
    const phpCellTone = row._cell_meta?.[columnKey]?.tone
    if (!hasFormatting && !phpCellTone && !row._tone) {
        return ''
    }
    const cellFmt = hasFormatting ? getCellFormatting(row._key, columnKey) : null
    const cellSurface = getCellSurfaceClass(row, columnKey)
    const hasCellColor =
        (cellFmt !== null && (cellFmt.tone !== null || cellFmt.palette !== null)) ||
        Boolean(phpCellTone && phpCellTone !== 'neutral')
    const hasCellBorderStart =
        cellFmt !== null && cellFmt.emphasis === 'border_start' && hasCellColor

    const parts: string[] = []
    if (cellSurface) {
        parts.push(cellSurface)
    }
    if ((sectionType === 'top' || sectionType === 'bottom') && !hasCellColor) {
        const rowBg = getRowBackgroundLayerClass(row)
        if (rowBg) {
            parts.push(rowBg)
        }
    }
    if (isFirstVisible && !hasCellBorderStart) {
        const rowBorder = getRowBorderStartClass(row)
        if (rowBorder) {
            parts.push(rowBorder)
        }
    }
    return parts.join(' ')
}

const EMPTY_CELL_CONTENT_BINDINGS: Record<string, string | undefined> = {}

function getCellContentBindings(
    row: TableRow<TCells>,
    columnKey: string,
): Record<string, string | undefined> {
    const hasFormatting = hasAnyEvaluatedFormatting.value
    const phpCellTone = row._cell_meta?.[columnKey]?.tone
    if (!hasFormatting && (!phpCellTone || phpCellTone === 'neutral')) {
        return EMPTY_CELL_CONTENT_BINDINGS
    }
    const rowEval = hasFormatting ? tableController.evaluatedFormatting.value.get(row._key) : undefined
    const presentation = resolveCellFormattingPresentation(
        rowEval?.row ?? null,
        rowEval?.cells.get(columnKey) ?? null,
        phpCellTone,
    )
    if (!presentation.hasColor && presentation.fontWeight === null && presentation.textDecoration === null) {
        return EMPTY_CELL_CONTENT_BINDINGS
    }
    return {
        'data-tabula-format-color': presentation.hasColor ? 'true' : undefined,
        'data-tabula-format-weight': presentation.fontWeight ?? undefined,
        'data-tabula-format-decoration': presentation.textDecoration ?? undefined,
        class: presentation.contentClasses || undefined,
    }
}

function getCellTooltip(row: TableRow<TCells>, columnKey: string): string | undefined {
    const cellFmt = getCellFormatting(row._key, columnKey)
    if (cellFmt !== null) {
        return cellFmt.tooltip ?? undefined
    }
    return row._cell_meta?.[columnKey]?.tooltip ?? undefined
}

function getCellIndicators(
    rowKey: string,
    columnKey: string,
    isFirstCell: boolean,
): Array<{
    key: string
    style: ResolvedFormattingStyle
    indicator: NonNullable<ResolvedFormattingStyle['indicator']>
}> {
    const list: Array<{
        key: string
        style: ResolvedFormattingStyle
        indicator: NonNullable<ResolvedFormattingStyle['indicator']>
    }> = []
    if (isFirstCell) {
        const rowFmt = getRowFormatting(rowKey)
        if (rowFmt?.indicator) {
            list.push({ key: 'row', style: rowFmt, indicator: rowFmt.indicator })
        }
    }
    const cellFmt = getCellFormatting(rowKey, columnKey)
    if (cellFmt?.indicator) {
        list.push({ key: `cell-${columnKey}`, style: cellFmt, indicator: cellFmt.indicator })
    }
    return list
}

const formattableColumnKeySet = computed<ReadonlySet<string>>(() => {
    const currentSchema = tableController.schema.value
    const cfConfig = currentSchema.conditional_formatting
    if (
        currentSchema.capabilities.conditional_formatting !== true ||
        !tableController.canEditFormattingRules.value ||
        !cfConfig ||
        cfConfig.allow_cell_scope === false
    ) {
        return EMPTY_KEY_SET
    }
    return new Set(cfConfig.fields.map((field) => field.key))
})

function toggleColMenu(colKey: string): void {
    openColMenuKey.value = openColMenuKey.value === colKey ? null : colKey
}

function onAddColumnFormattingRule(colKey: string): void {
    openColMenuKey.value = null
    emit('open-formatting', colKey)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(tableController.schema.value.row_actions, row, {
        preserveGroups: true,
    })
}

const rowActionsMenuEnabled = computed(
    () => tableController.schema.value.row_actions_menu?.enabled === true,
)

const rowActionsMenuLabel = computed(
    () =>
        tableController.schema.value.row_actions_menu?.label ||
        translate(tableController.schema.value, plugin.t, 'accessibility.row_actions'),
)

function getFlattenedRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(tableController.schema.value.row_actions, row)
}

function isSelectedAutoPinned(
    row: TableRow<TCells>,
    sectionType: RenderedRowSection['sectionType'],
): boolean {
    return (
        sectionType === 'top' &&
        tableController.schema.value.selection.pin_selected_rows !== false &&
        tableController.isRowSelected(row)
    )
}

function rowGroupMenuId(rowKey: string, groupKey: string): string {
    return `${rowKey}:${groupKey}`
}

function closeAllRowActionMenus(): void {
    openRowGroupKey.value = null
    openRowActionsMenuKey.value = null
}

function toggleRowActionGroup(rowKey: string, groupKey: string): void {
    const id = rowGroupMenuId(rowKey, groupKey)
    openRowActionsMenuKey.value = null
    openRowGroupKey.value = openRowGroupKey.value === id ? null : id
}

function toggleRowActionsMenu(rowKey: string): void {
    openRowGroupKey.value = null
    openRowActionsMenuKey.value = openRowActionsMenuKey.value === rowKey ? null : rowKey
}

async function triggerRowAction(action: ActionSchema, row: TableRow<TCells>): Promise<void> {
    closeAllRowActionMenus()
    await tableController.triggerAction(action, 'row', row)
}

function onOpenRowHistory(rowKey: string): void {
    closeAllRowActionMenus()
    void tableController.changeHistory.openDrawer(rowKey)
}

function isRowExpandedInGrid(rowKey: string): boolean {
    const exp = tableController.expanded.value
    return exp === true || exp[rowKey] === true
}
function isRowDetailOpen(row: TableRow<TCells>): boolean {
    if (isSlideOverDetail.value) {
        return tableController.activeDrawerRowKey.value === row._key
    }
    return isRowExpandedInGrid(row._key)
}

async function onToggleRowDetail(row: TableRow<TCells>): Promise<void> {
    await openRowDetail(tableController, tableController.schema.value, row)
}

function onHoverRowDetail(row: TableRow<TCells>): void {
    if (row._expandable === false) {
        return
    }
    tableController.prefetchRowDetails(row._key)
}

function getColumnSummaryItems(colId: string): readonly TableSummaryItem[] {
    return tableController.summaries.value[colId] ?? []
}

function renderSummaryValue(
    item: TableSummaryItem,
    col: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): string {
    return formatSummaryItem(
        item,
        resolveColumnSchema(col),
        tableController.schema.value,
        plugin.formatters,
    )
}

const showSummaryComparison = computed<boolean>(
    () =>
        tableController.isComparisonActive.value &&
        tableController.schema.value.period_comparison?.compare_summaries !== false,
)

const showGroupComparison = computed<boolean>(
    () =>
        tableController.isComparisonActive.value &&
        tableController.schema.value.period_comparison?.compare_groups !== false,
)

function resolveComparisonSparkline(
    comparison: SummaryComparisonPayload | null | undefined,
): ComparisonSparklinePayload | null {
    if (!comparison || 'by_currency' in comparison) {
        return null
    }
    return comparison.sparkline ?? null
}

function resolveComparisonSentiment(
    comparison: SummaryComparisonPayload | null | undefined,
): ComparisonSentiment {
    if (!comparison || 'by_currency' in comparison) {
        return 'neutral'
    }
    return comparison.sentiment
}

function getCellComparison(
    row: TableRow<TCells>,
    columnKey: string,
): ComparisonMetricPayload | null {
    if (
        !tableController.isComparisonActive.value ||
        tableController.schema.value.period_comparison?.row_comparison_enabled === false
    ) {
        return null
    }
    const colSchema = columnRenderMeta.value.get(columnKey)?.schema
    if (colSchema?.component.name === 'tabula:masked-text') {
        return null
    }
    return row._cell_meta?.[columnKey]?.comparison ?? null
}

function resolveCellComparisonCurrency(
    row: TableRow<TCells>,
    columnKey: string,
): string | undefined {
    const colSchema = columnRenderMeta.value.get(columnKey)?.schema
    if (
        colSchema &&
        (colSchema.component.name === 'tabula:money' ||
            colSchema.component.name === 'tabula:editable-money')
    ) {
        return resolveMoneyCurrency(row, colSchema, colSchema.component.props)
    }
    return undefined
}

useOutsideDismiss(
    () =>
        openRowGroupKey.value !== null ||
        openRowActionsMenuKey.value !== null ||
        openColMenuKey.value !== null ||
        isFillMenuOpen.value,
    {
        isInside: (target) => {
            if (!(target instanceof Element)) {
                return false
            }
            if (
                (openRowGroupKey.value !== null || openRowActionsMenuKey.value !== null) &&
                target.closest('[data-tabula-row-action-group]') === null
            ) {
                return false
            }
            if (
                openColMenuKey.value !== null &&
                target.closest('[data-tabula-col-menu-root]') === null
            ) {
                return false
            }
            if (
                isFillMenuOpen.value &&
                target.closest('[data-tabula-fill-menu]') === null &&
                target.closest('[data-tabula-fill-handle]') === null
            ) {
                return false
            }
            return true
        },
        onDismiss: (reason, event) => {
            if (reason === 'escape') {
                closeAllRowActionMenus()
                openColMenuKey.value = null
                isFillMenuOpen.value = false
                return
            }
            const target = event.target
            if (!(target instanceof Element && target.closest('[data-tabula-row-action-group]'))) {
                closeAllRowActionMenus()
            }
            if (!(target instanceof Element && target.closest('[data-tabula-col-menu-root]'))) {
                openColMenuKey.value = null
            }
            if (
                !(
                    target instanceof Element &&
                    (target.closest('[data-tabula-fill-menu]') ||
                        target.closest('[data-tabula-fill-handle]'))
                )
            ) {
                isFillMenuOpen.value = false
            }
        },
    },
)

onScopeDispose(() => {
    clearResizeTracking()
    disconnectLayoutObserver()
    cancelVirtualScrollRaf()
    cancelPendingPointerEnter()
    unregisterSpreadsheetKeydown?.()
    resetWheelTracking()
    unregisterVirtualScroller?.()
    if (syncRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(syncRafId)
        syncRafId = null
    }
    if (typeof document !== 'undefined') {
        document.removeEventListener('pointerdown', onDocumentPointerDown)
        document.removeEventListener('copy', onDocumentCopy)
        document.removeEventListener('paste', onDocumentPaste)
    }
    if (typeof window !== 'undefined') {
        window.removeEventListener('resize', onWindowResize)
        if (windowResizeRafId !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(windowResizeRafId)
            windowResizeRafId = null
        }
        if (virtualMeasureRafId !== null && typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(virtualMeasureRafId)
            virtualMeasureRafId = null
        }
    }
    virtualMeasurePasses = 0
    virtualMeasureDeferred = false
})

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    handleRowSurfaceClick({
        row,
        event,
        table: tableController,
        schema: tableController.schema.value,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
    })
}

function onDiagnoseRowSelection(row: TableRow<TCells>): void {
    const selectedForCohort = tableController.selectAllMatching.value
        ? tableController.selectedRowsOnPage.value.map((entry) => entry._key)
        : tableController.selectedKeys.value
    const rowKeys =
        row._selectable !== false && tableController.activeSelectionCohort.value !== null
            ? Array.from(new Set([row._key, ...selectedForCohort.slice(0, 5)]))
            : [row._key]
    void tableController.ai.diagnoseActionEligibility({
        rowKeys,
        actionScope: 'selection',
    })
}

const activeCommentsConfig = computed(() =>
    tableController.schema.value.capabilities.comments &&
    tableController.schema.value.comments?.enabled
        ? tableController.schema.value.comments
        : null,
)

function getRowCommentsBadge(row: TableRow<TCells>) {
    const cfg = activeCommentsConfig.value
    if (!cfg || !cfg.show_row_indicator) {
        return null
    }
    const summary = row._comments
    if (!summary || summary.total <= 0) {
        return null
    }
    return summary
}

function getCellCommentIndicator(row: TableRow<TCells>, columnKey: string) {
    const cfg = activeCommentsConfig.value
    if (
        !cfg ||
        !cfg.allow_cell_comments ||
        !cfg.show_cell_indicators ||
        !cfg.commentable_columns.includes(columnKey)
    ) {
        return null
    }
    const summary = row._comments?.cells?.[columnKey]
    if (!summary || summary.total <= 0) {
        return null
    }
    return summary
}

function getCellCommentLabel(columnKey: string, count: number, unresolved: number): string {
    const columnLabel = columnRenderMeta.value.get(columnKey)?.schema.label ?? columnKey
    return translate(tableController.schema.value, plugin.t, 'comments.aria_cell_badge', {
        count,
        unresolved,
        column: columnLabel,
    })
}

function getRowCommentLabel(count: number, unresolved: number): string {
    return translate(tableController.schema.value, plugin.t, 'comments.aria_row_badge', {
        count,
        unresolved,
    })
}

function onOpenRowComments(rowKey: string): void {
    void tableController.comments?.openRowComments(rowKey, null)
}

function onOpenCellCommentPopover(
    event: MouseEvent,
    rowKey: string,
    columnKey: string,
): void {
    const target = event.currentTarget
    const anchorEl =
        target instanceof HTMLElement
            ? (target.closest('td') ?? target)
            : null
    if (!anchorEl) {
        void tableController.comments?.openRowComments(rowKey, columnKey)
        return
    }
    void tableController.comments?.openCellPopover(rowKey, columnKey, anchorEl)
}
</script>

<template>
    <div
        ref="scrollContainerEl"
        data-tabula-scroll-container
        :data-tabula-max-height="effectiveMaxHeight ?? undefined"
        :tabindex="effectiveMaxHeight ? 0 : isRangeSelectionEnabled ? -1 : undefined"
        :role="effectiveMaxHeight ? 'region' : undefined"
        :aria-label="
            effectiveMaxHeight
                ? translate(tableController.schema.value, plugin.t, 'accessibility.table_label')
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
                      // The virtual layout owns scroll position. Browser scroll anchoring would
                      // re-write scrollTop whenever rows/spacers change height (a 100 -> 0 -> 100 loop).
                      ...(isVirtualMode ? { overflowAnchor: 'none' } : {}),
                  }
                : undefined
        "
        @scroll="onScrollContainerScroll"
        @wheel="onScrollContainerWheel"
        @copy="onScrollContainerCopy"
        @paste="onScrollContainerPaste"
    >
        <p
            v-if="reorderEnabled"
            data-tabula-reorder-status
            class="sr-only"
            aria-live="polite"
        >
            {{ tableController.reorderAnnouncement.value }}
        </p>

        <p
            v-if="isSpreadsheetEditingEnabled || isFindReplaceEnabled"
            data-tabula-spreadsheet-status
            class="sr-only"
            aria-live="polite"
        >
            {{ spreadsheetStatusAnnouncement }}
        </p>

        <div
            v-if="activeSpreadsheetEditing.pendingLargePaste.value"
            data-tabula-large-paste-confirm
            role="alertdialog"
            aria-label="Confirm large paste"
            :aria-describedby="largePasteMessageId"
            class="sticky start-0 z-30 flex flex-wrap items-center justify-between gap-2 border-b border-amber-300 bg-amber-50 px-4 py-2 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-100"
            @keydown.escape.prevent.stop="onCancelPendingPaste"
        >
            <span :id="largePasteMessageId">{{ largePasteConfirmMessage }}</span>
            <div class="flex items-center gap-2">
                <button
                    ref="largePasteCancelEl"
                    type="button"
                    data-tabula-large-paste-cancel
                    class="inline-flex min-h-7 items-center rounded-md border border-amber-400/60 bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onCancelPendingPaste"
                >
                    {{ translate(tableController.schema.value, plugin.t, 'actions.cancel') }}
                </button>
                <button
                    type="button"
                    data-tabula-large-paste-submit
                    class="inline-flex min-h-7 items-center rounded-md bg-tabula-accent px-2.5 py-1 font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:bg-indigo-600 dark:text-white"
                    @click="onConfirmPendingPaste"
                >
                    {{ translate(tableController.schema.value, plugin.t, 'actions.confirm') }}
                </button>
            </div>
        </div>

        <table
            ref="tableEl"
            :aria-rowcount="isVirtualMode && virtualTotalCount > 0 ? virtualTotalCount : undefined"
            class="w-full border-separate border-spacing-0 text-start text-sm text-tabula-text"
            :class="ui?.table"
        >
            <thead
                ref="theadEl"
                :class="[
                    isMinimal
                        ? [
                              'text-[11px] font-semibold tracking-wide text-tabula-muted',
                              effectiveMaxHeight ? 'bg-tabula-surface' : 'bg-transparent',
                          ]
                        : 'bg-tabula-surface-subtle text-xs font-semibold tracking-wide text-tabula-muted',
                    effectiveMaxHeight ? 'sticky top-0 z-20' : '',
                    ui?.thead,
                ]"
            >
                <tr v-for="(headerGroup, groupIndex) in headerGroups" :key="headerGroup.id">
                    <th
                        v-if="reorderEnabled && groupIndex === 0"
                        scope="col"
                        data-tabula-pin-util="reorder"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="utilityRenderMeta.leadingStyles.reorder"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-14' : 'w-16',
                            densityUtilityHeaderPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses.thead.reorder,
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">Reorder</span>
                    </th>

                    <th
                        v-if="rowPinningEnabled && groupIndex === 0"
                        scope="col"
                        data-tabula-pin-util="rowPinning"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="utilityRenderMeta.leadingStyles.rowPinning"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-7' : 'w-9',
                            densityUtilityHeaderPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses.thead.rowPinning,
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">Pin</span>
                    </th>

                    <th
                        v-if="selectionEnabled && groupIndex === 0"
                        scope="col"
                        data-tabula-pin-util="selection"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="utilityRenderMeta.leadingStyles.selection"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-8' : 'w-10',
                            densitySelectionHeaderPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses.thead.selection,
                            ui?.th,
                        ]"
                    >
                        <input
                            type="checkbox"
                            :checked="tableController.isAllOnPageSelected.value"
                            :indeterminate="tableController.isSomeOnPageSelected.value"
                            :aria-label="
                                translate(
                                    tableController.schema.value,
                                    plugin.t,
                                    'accessibility.select_all_rows',
                                )
                            "
                            data-tabula-select-all-page
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            @change="tableController.toggleSelectAllOnPage()"
                        />
                    </th>

                    <th
                        v-if="expandingEnabled && groupIndex === 0"
                        scope="col"
                        data-tabula-pin-util="expanding"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="utilityRenderMeta.leadingStyles.expanding"
                        class="text-center align-middle"
                        :class="[
                            isMinimal ? 'w-8' : 'w-10',
                            densityUtilityHeaderPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses.thead.expanding,
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">Details</span>
                    </th>

                    <th
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        scope="col"
                        :colspan="header.colSpan > 1 ? header.colSpan : undefined"
                        :aria-sort="getAriaSort(header.column)"
                        :data-tabula-col-header="
                            !header.isPlaceholder && header.subHeaders.length === 0
                                ? header.column.id
                                : undefined
                        "
                        :data-tabula-pin-edge="
                            header.subHeaders.length === 0 || (header.isPlaceholder && header.colSpan === 1)
                                ? columnRenderMeta.get(header.column.id)?.pinEdge
                                : undefined
                        "
                        :data-tabula-column-group="header.column.columnDef.meta?.group?.key"
                        :data-tabula-draggable-column="
                            canDragColumnHeader(header) ? header.column.id : undefined
                        "
                        :data-tabula-column-drop-edge="
                            dragOverColumnKey === header.column.id
                                ? (dragOverColumnEdge ?? undefined)
                                : undefined
                        "
                        :style="
                            header.subHeaders.length === 0 || (header.isPlaceholder && header.colSpan === 1)
                                ? columnRenderMeta.get(header.column.id)?.leafStyle
                                : getColumnWidthStyle(header.column)
                        "
                        class="whitespace-nowrap font-semibold"
                        :class="[
                            densityHeaderPadding,
                            canResizeHeader(header) ? densityResizableHeaderEndPadding : '',
                            columnRenderMeta.get(header.column.id)?.alignClass ??
                                alignmentClass(header.column.columnDef.meta?.align),
                            header.subHeaders.length === 0 || (header.isPlaceholder && header.colSpan === 1)
                                ? (columnRenderMeta.get(header.column.id)?.theadPinClass ?? 'relative')
                                : 'relative',
                            openColMenuKey === header.column.id ? 'z-30' : '',
                            header.column.columnDef.meta?.group ||
                            groupIndex === headerGroups.length - 1
                                ? headerBottomBorderClass
                                : '',
                            dragOverColumnKey === header.column.id && dragOverColumnEdge === 'start'
                                ? 'border-s-2 border-s-tabula-accent'
                                : dragOverColumnKey === header.column.id && dragOverColumnEdge === 'end'
                                  ? 'border-e-2 border-e-tabula-accent'
                                  : '',
                            ui?.th,
                        ]"
                        @dragover="onColumnDragOver(header, $event)"
                        @dragleave="onColumnDragLeave(header, $event)"
                        @drop="onColumnDrop(header, $event)"
                        @dragend="onColumnDragEnd"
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
                                <span
                                    v-if="canDragColumnHeader(header)"
                                    :data-tabula-column-drag-handle="header.column.id"
                                    :draggable="isResizingAnyColumn ? 'false' : 'true'"
                                    :aria-label="
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            'columns.reorder',
                                            {
                                                column: resolveColumnSchema(header.column).label,
                                            },
                                        )
                                    "
                                    :title="
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            'columns.reorder',
                                            {
                                                column: resolveColumnSchema(header.column).label,
                                            },
                                        )
                                    "
                                    class="inline-flex shrink-0 items-center justify-center rounded p-0.5 text-tabula-muted/70 transition-colors"
                                    :class="
                                        isResizingAnyColumn
                                            ? 'pointer-events-none cursor-default opacity-40'
                                            : 'cursor-grab hover:bg-tabula-surface-subtle hover:text-tabula-text active:cursor-grabbing'
                                    "
                                    @click.stop
                                    @dragstart="onColumnDragStart(header, $event)"
                                    @dragend="onColumnDragEnd"
                                >
                                    <component :is="gripIcon" class="h-3.5 w-3.5" />
                                </span>
                                <slot
                                    v-if="getHeaderSlot(header.column.id)"
                                    :name="`header-${header.column.id}`"
                                    :header="header"
                                    :column="resolveColumnSchema(header.column)"
                                    :table="tableController"
                                />
                                <button
                                    v-else-if="header.column.getCanSort()"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded px-1 text-tabula-text transition-colors hover:text-tabula-accent"
                                    :class="[
                                        densitySortButtonHeight,
                                        !canDragColumnHeader(header) ? '-ms-1' : '',
                                    ]"
                                    @click="onHeaderSortClick(header, $event)"
                                >
                                    <span>{{ resolveColumnSchema(header.column).label }}</span>
                                    <span
                                        v-if="resolveColumnSchema(header.column).unit"
                                        class="text-[11px] font-normal text-tabula-muted"
                                    >
                                        ({{ resolveColumnSchema(header.column).unit }})
                                    </span>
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
                                    <span
                                        v-if="getSortPriorityBadge(header.column) !== null"
                                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                                    >
                                        {{ getSortPriorityBadge(header.column) }}
                                    </span>
                                </button>
                                <span v-else class="inline-flex items-center gap-1">
                                    <span>{{ resolveColumnSchema(header.column).label }}</span>
                                    <span
                                        v-if="resolveColumnSchema(header.column).unit"
                                        class="text-[11px] font-normal text-tabula-muted"
                                    >
                                        ({{ resolveColumnSchema(header.column).unit }})
                                    </span>
                                </span>

                                <div
                                    v-if="formattableColumnKeySet.has(header.column.id)"
                                    data-tabula-col-menu-root
                                    class="relative inline-flex shrink-0"
                                >
                                    <button
                                        type="button"
                                        :data-tabula-col-menu="header.column.id"
                                        aria-haspopup="menu"
                                        :aria-expanded="openColMenuKey === header.column.id"
                                        :aria-label="
                                            translate(
                                                tableController.schema.value,
                                                plugin.t,
                                                'formatting.column_menu_label',
                                                {
                                                    column: resolveColumnSchema(header.column).label,
                                                },
                                            )
                                        "
                                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted/70 transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click.stop="toggleColMenu(header.column.id)"
                                        @keydown="
                                            handleMenuTriggerKeydown($event, {
                                                isOpen: openColMenuKey === header.column.id,
                                                open: () => {
                                                    openColMenuKey = header.column.id
                                                },
                                                close: () => {
                                                    openColMenuKey = null
                                                },
                                                waitForRender: nextTick,
                                            })
                                        "
                                    >
                                        <component :is="moreVerticalIcon" class="h-3.5 w-3.5" />
                                    </button>

                                    <div
                                        v-if="openColMenuKey === header.column.id"
                                        role="menu"
                                        class="absolute end-0 top-full z-30 mt-1 min-w-44 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start normal-case tracking-normal shadow-lg"
                                        @keydown="
                                            handleMenuKeydown($event, () => {
                                                openColMenuKey = null
                                            })
                                        "
                                    >
                                        <button
                                            type="button"
                                            role="menuitem"
                                            :data-tabula-col-add-formatting="header.column.id"
                                            class="flex w-full items-center gap-2 px-3 py-1.5 text-start text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @click.stop="onAddColumnFormattingRule(header.column.id)"
                                        >
                                            <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                                            <span>
                                                {{
                                                    translate(
                                                        tableController.schema.value,
                                                        plugin.t,
                                                        'formatting.add_for_column',
                                                    )
                                                }}
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div
                                v-if="canResizeHeader(header)"
                                role="separator"
                                aria-orientation="vertical"
                                tabindex="0"
                                draggable="false"
                                :aria-label="
                                    translate(tableController.schema.value, plugin.t, 'columns.resize', {
                                        column: resolveColumnSchema(header.column).label,
                                    })
                                "
                                :title="
                                    translate(
                                        tableController.schema.value,
                                        plugin.t,
                                        'columns.resize_title',
                                    )
                                "
                                :data-tabula-resize-handle="header.column.id"
                                :data-tabula-resizing="
                                    header.column.getIsResizing() ||
                                    activeResizeColumnKey === header.column.id
                                        ? 'true'
                                        : undefined
                                "
                                class="group/resize absolute inset-y-0 end-0 z-10 w-3.5 cursor-col-resize select-none touch-none hover:bg-tabula-accent/15 focus-visible:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    header.column.getIsResizing() ||
                                    activeResizeColumnKey === header.column.id
                                        ? 'bg-tabula-accent/25'
                                        : ''
                                "
                                @click.stop
                                @dragstart.stop.prevent
                                @pointerdown.stop="onResizeHandlePointerDown(header)"
                                @mousedown.stop="onResizeHandleMouseDown(header, $event)"
                                @touchstart.stop="onResizeHandleTouchStart(header, $event)"
                                @dblclick.stop="tableController.autoFitColumn(header.column.id)"
                                @keydown="onResizeHandleKeydown(header, $event)"
                            >
                                <span
                                    aria-hidden="true"
                                    data-tabula-resize-grip
                                    class="pointer-events-none absolute inset-y-1.5 end-1 rounded-full transition-all"
                                    :class="
                                        header.column.getIsResizing() ||
                                        activeResizeColumnKey === header.column.id
                                            ? 'w-[3px] bg-tabula-accent'
                                            : 'w-0.5 bg-tabula-border group-hover/resize:w-[3px] group-hover/resize:bg-tabula-accent group-focus-visible/resize:w-[3px] group-focus-visible/resize:bg-tabula-accent'
                                    "
                                />
                            </div>
                        </template>
                    </th>

                    <th
                        v-if="rowActionsEnabled && groupIndex === 0"
                        scope="col"
                        data-tabula-pin-util="rowActions"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        :style="utilityRenderMeta.rowActionsStyle"
                        class="whitespace-nowrap text-end align-middle font-semibold"
                        :class="[
                            densityHeaderPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.rowActionsPinClasses.thead,
                            ui?.th,
                        ]"
                    >
                        <span class="sr-only">
                            {{
                                translate(
                                    tableController.schema.value,
                                    plugin.t,
                                    'accessibility.row_actions',
                                )
                            }}
                        </span>
                    </th>
                </tr>

                <tr
                    v-if="showHeaderFiltersRow"
                    data-tabula-filter-header-row
                    class="normal-case tracking-normal"
                    :class="
                        isMinimal
                            ? effectiveMaxHeight
                                ? 'bg-tabula-surface'
                                : 'bg-transparent'
                            : 'bg-tabula-surface'
                    "
                >
                    <th
                        v-if="reorderEnabled"
                        :style="utilityRenderMeta.leadingStyles.reorder"
                        :class="[
                            densityUtilityHeaderFilterPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses['thead-filter'].reorder,
                        ]"
                    />
                    <th
                        v-if="rowPinningEnabled"
                        :style="utilityRenderMeta.leadingStyles.rowPinning"
                        :class="[
                            densityUtilityHeaderFilterPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses['thead-filter'].rowPinning,
                        ]"
                    />
                    <th
                        v-if="selectionEnabled"
                        :style="utilityRenderMeta.leadingStyles.selection"
                        :class="[
                            densitySelectionHeaderFilterPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses['thead-filter'].selection,
                        ]"
                    />
                    <th
                        v-if="expandingEnabled"
                        :style="utilityRenderMeta.leadingStyles.expanding"
                        :class="[
                            densityUtilityHeaderFilterPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.leadingPinClasses['thead-filter'].expanding,
                        ]"
                    />
                    <th
                        v-for="col in visibleLeafColumns"
                        :key="`hdr-filter-${col.id}`"
                        :data-tabula-pin-edge="columnRenderMeta.get(col.id)?.pinEdge"
                        :style="columnRenderMeta.get(col.id)?.leafStyle"
                        class="align-top font-normal"
                        :class="[
                            densityHeaderFilterPadding,
                            headerBottomBorderClass,
                            columnRenderMeta.get(col.id)?.theadFilterPinClass ?? '',
                        ]"
                    >
                        <TableFilters
                            v-if="filterByColumnKey.get(col.id)"
                            compact
                            :density="tableController.density.value"
                            :filters="[filterByColumnKey.get(col.id)!]"
                            :values="tableController.queryState.value.filters"
                            :schema="tableController.schema.value"
                            :ui="ui"
                            :fetch-options="tableController.fetchFilterOptions"
                            :options-cache="tableController.filterOptionsCache.value"
                            :loading-options="tableController.loadingFilterOptions.value"
                            :options-has-more="tableController.filterOptionsHasMore.value"
                            :options-error="tableController.filterOptionsError.value"
                            @update:filter="tableController.setFilter"
                        >
                            <template v-for="slotName in getFilterSlotNames(slots)" #[slotName]="slotProps">
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </th>
                    <th
                        v-if="rowActionsEnabled"
                        :style="utilityRenderMeta.rowActionsStyle"
                        :class="[
                            densityHeaderFilterPadding,
                            headerBottomBorderClass,
                            utilityRenderMeta.rowActionsPinClasses['thead-filter'],
                        ]"
                    />
                </tr>

                <tr
                    v-if="showHeaderFiltersRow && unmappedHeaderFilters.length > 0"
                    data-tabula-filter-header-extra
                    class="normal-case tracking-normal"
                    :class="
                        isMinimal
                            ? effectiveMaxHeight
                                ? 'bg-tabula-surface'
                                : 'bg-transparent'
                            : 'bg-tabula-surface'
                    "
                >
                    <th
                        :colspan="visibleColumnCount"
                        class="text-start font-normal"
                        :class="[densityUnmappedHeaderFilterPadding, headerBottomBorderClass]"
                    >
                        <TableFilters
                            :density="tableController.density.value"
                            :filters="unmappedHeaderFilters"
                            :values="tableController.queryState.value.filters"
                            :schema="tableController.schema.value"
                            :ui="ui"
                            :fetch-options="tableController.fetchFilterOptions"
                            :options-cache="tableController.filterOptionsCache.value"
                            :loading-options="tableController.loadingFilterOptions.value"
                            :options-has-more="tableController.filterOptionsHasMore.value"
                            :options-error="tableController.filterOptionsError.value"
                            @update:filter="tableController.setFilter"
                        >
                            <template v-for="slotName in getFilterSlotNames(slots)" #[slotName]="slotProps">
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </th>
                </tr>

                <tr
                    v-if="effectiveTopScrollbar && hasHorizontalOverflow"
                    data-tabula-top-scrollbar-row
                >
                    <th
                        :colspan="visibleColumnCount"
                        class="p-0 font-normal"
                        :class="[
                            headerBottomBorderClass,
                            isMinimal ? 'bg-tabula-surface' : 'bg-tabula-surface-subtle',
                        ]"
                    >
                        <div
                            class="sticky start-0 overflow-hidden"
                            :style="{ width: `${containerClientWidth}px` }"
                        >
                            <div
                                ref="topScrollbarEl"
                                data-tabula-top-scrollbar
                                aria-hidden="true"
                                tabindex="-1"
                                class="overflow-x-auto overflow-y-hidden"
                                @scroll="onTopScrollbarScroll"
                            >
                                <div :style="{ width: `${tableScrollWidth}px`, height: '1px' }" />
                            </div>
                        </div>
                    </th>
                </tr>
            </thead>

            <tbody
                :data-tabula-loading-rows="isRefetchingRows ? 'true' : undefined"
                :aria-busy="tableController.isFetching.value ? 'true' : undefined"
                :class="[
                    '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-b [&>tr:not(:last-child):not([data-tabula-virtual-spacer])>th]:border-b',
                    isMinimal
                        ? '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-tabula-border/50 [&>tr:not(:last-child):not([data-tabula-virtual-spacer])>th]:border-tabula-border/50 bg-transparent'
                        : '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-tabula-border [&>tr:not(:last-child):not([data-tabula-virtual-spacer])>th]:border-tabula-border bg-tabula-surface',
                    ui?.tbody,
                ]"
            >
                <tr v-if="showEmptyState">
                    <td :colspan="visibleColumnCount" class="px-6 py-12 text-center" :class="ui?.empty">
                        <TableEmptyState
                            :schema="tableController.schema.value"
                            :has-active-filters="tableController.hasActiveFilters.value"
                            :empty-state="tableController.schema.value.empty_state"
                            :on-clear-filters="tableController.clearAllFilters"
                            :on-trigger-action="
                                (action) => tableController.triggerAction(action, 'table')
                            "
                            :on-open-diagnostics="() => emit('open-ai-diagnostics')"
                            show-icon
                            show-actions
                        >
                            <template v-if="slots.empty" #empty="slotProps">
                                <slot name="empty" v-bind="slotProps" />
                            </template>
                        </TableEmptyState>
                    </td>
                </tr>

                <template v-else>
                    <template v-for="block in displayBlocks" :key="block.id">
                        <tr
                            v-if="block.kind === 'spacer'"
                            :data-tabula-virtual-spacer="block.position"
                            aria-hidden="true"
                            class="border-0!"
                            :style="{ height: `${block.height}px`, border: '0px' }"
                        >
                            <td
                                :colspan="visibleColumnCount"
                                class="border-0! p-0!"
                                :style="{
                                    height: `${block.height}px`,
                                    padding: '0px',
                                    border: '0px',
                                    lineHeight: '0',
                                }"
                            />
                        </tr>

                        <tr
                            v-else-if="block.kind === 'group-header'"
                            :data-tabula-group-header="block.group.key"
                            :data-tabula-group-path="block.path"
                            :data-tabula-group-depth="block.depth"
                            class="text-xs font-semibold text-tabula-text"
                            :class="
                                isMinimal
                                    ? 'bg-transparent'
                                    : block.depth > 0
                                      ? 'bg-tabula-surface-subtle/50'
                                      : 'bg-tabula-surface-subtle/80'
                            "
                        >
                            <th
                                v-if="reorderEnabled"
                                :style="utilityRenderMeta.leadingStyles.reorder"
                                :class="[
                                    densityGroupUtilityHeaderPadding,
                                    headerBottomBorderClass,
                                    utilityRenderMeta.leadingPinClasses['tbody-group'].reorder,
                                ]"
                            />
                            <th
                                v-if="rowPinningEnabled"
                                :style="utilityRenderMeta.leadingStyles.rowPinning"
                                :class="[
                                    densityGroupUtilityHeaderPadding,
                                    headerBottomBorderClass,
                                    utilityRenderMeta.leadingPinClasses['tbody-group'].rowPinning,
                                ]"
                            />
                            <th
                                v-if="selectionEnabled"
                                :style="utilityRenderMeta.leadingStyles.selection"
                                :class="[
                                    densityGroupSelectionHeaderPadding,
                                    headerBottomBorderClass,
                                    utilityRenderMeta.leadingPinClasses['tbody-group'].selection,
                                ]"
                            />
                            <th
                                v-if="expandingEnabled"
                                :style="utilityRenderMeta.leadingStyles.expanding"
                                :class="[
                                    densityGroupUtilityHeaderPadding,
                                    headerBottomBorderClass,
                                    utilityRenderMeta.leadingPinClasses['tbody-group'].expanding,
                                ]"
                            />
                            <td
                                v-for="(col, colIdx) in visibleLeafColumns"
                                :key="`grp-${block.group.key}-${col.id}`"
                                :data-tabula-pin-edge="columnRenderMeta.get(col.id)?.pinEdge"
                                :style="columnRenderMeta.get(col.id)?.leafStyle"
                                class="align-middle"
                                :class="[
                                    densityGroupHeaderPadding,
                                    headerBottomBorderClass,
                                    columnRenderMeta.get(col.id)?.alignClass ?? '',
                                    columnRenderMeta.get(col.id)?.tbodyGroupPinClass ?? '',
                                ]"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div
                                        v-if="colIdx === 0"
                                        class="inline-flex flex-wrap items-center gap-1.5"
                                        :style="
                                            block.depth > 0
                                                ? { paddingInlineStart: `${block.depth * 20}px` }
                                                : undefined
                                        "
                                    >
                                        <button
                                            type="button"
                                            :data-tabula-group-toggle="block.group.key"
                                            :aria-expanded="!block.isCollapsed"
                                            :aria-label="
                                                block.depth > 0
                                                    ? `${block.group.label} (${block.group.count}), level ${block.depth + 1}`
                                                    : undefined
                                            "
                                            class="inline-flex items-center gap-2 text-start font-semibold text-tabula-text hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @click="toggleGroupCollapsed(block.collapseKey)"
                                        >
                                            <component
                                                :is="
                                                    block.isCollapsed
                                                        ? chevronRightIcon
                                                        : chevronDownIcon
                                                "
                                                class="h-3.5 w-3.5 shrink-0"
                                                :class="block.isCollapsed ? 'rtl:rotate-180' : ''"
                                            />
                                            <span>{{ block.group.label }}</span>
                                            <span
                                                data-tabula-group-count
                                                class="inline-flex items-center rounded-full bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-muted ring-1 ring-tabula-border"
                                            >
                                                {{ block.group.count }}
                                            </span>
                                        </button>

                                        <TableVarianceBadge
                                            v-if="showGroupComparison && block.group.comparison?.count"
                                            :comparison="block.group.comparison.count"
                                            :schema="tableController.schema.value"
                                            :meta="tableController.comparisonMeta.value"
                                            variant="group"
                                            :ui="ui"
                                        />
                                    </div>

                                    <div
                                        v-if="getGroupColumnSubtotals(block.group, col.id).length > 0"
                                        :data-tabula-group-subtotal="col.id"
                                        class="ms-auto flex flex-wrap items-center gap-2 font-mono text-[11px] tabular-nums text-tabula-muted"
                                    >
                                        <span
                                            v-for="item in getGroupColumnSubtotals(block.group, col.id)"
                                            :key="item.key"
                                            class="inline-flex flex-wrap items-center gap-1"
                                        >
                                            <span>
                                                {{ item.label ? `${item.label}: ` : '' }}{{ renderSummaryValue(item, col) }}
                                            </span>
                                            <TableVarianceBadge
                                                v-if="showGroupComparison && item.comparison"
                                                :comparison="item.comparison"
                                                :column="columnRenderMeta.get(col.id)?.schema ?? resolveColumnSchema(col)"
                                                :schema="tableController.schema.value"
                                                :meta="tableController.comparisonMeta.value"
                                                variant="group"
                                                :ui="ui"
                                            />
                                        </span>
                                    </div>
                                </div>
                            </td>
                            <th
                                v-if="rowActionsEnabled"
                                :style="utilityRenderMeta.rowActionsStyle"
                                :class="[
                                    densityGroupHeaderPadding,
                                    headerBottomBorderClass,
                                    utilityRenderMeta.rowActionsPinClasses['tbody-group'],
                                ]"
                            />
                        </tr>

                        <template v-else-if="block.kind === 'row'">
                            <tr
                                :data-tabula-row="block.row.original._key"
                                :data-tabula-virtual-index="block.virtualIndex"
                                :aria-rowindex="block.virtualIndex !== undefined ? block.virtualIndex + 1 : undefined"
                                :data-tabula-loading-rows="isRefetchingRows ? 'true' : undefined"
                                :data-tabula-row-pinned="
                                    block.sectionType === 'top' || block.sectionType === 'bottom'
                                        ? block.sectionType
                                        : undefined
                                "
                                :data-tabula-row-locked="
                                    lockedByOtherKeys.has(block.row.original._key) ? 'true' : undefined
                                "
                                :data-tabula-attachment-row-drop="
                                    fileDropRowKey === block.row.original._key ? 'true' : undefined
                                "
                                :data-tabula-highlighted="
                                    tableController.highlightedRowKey.value === block.row.original._key
                                        ? 'true'
                                        : undefined
                                "
                                :data-tabula-focused="
                                    tableController.focusedRowKey.value === block.row.original._key
                                        ? 'true'
                                        : undefined
                                "
                                :data-tabula-row-flash="getRowFlashType(block.row.original._key)"
                                :data-tabula-row-format-rules="getRowFormatRulesAttr(block.row.original._key)"
                                :title="getRowFormatting(block.row.original._key)?.tooltip ?? undefined"
                                :draggable="reorderEnabled && tableController.canReorder.value"
                                class="transition-colors hover:bg-tabula-surface-subtle/60"
                                :class="[
                                    getRowSurfaceClass(block.row.original, block.sectionType),
                                    block.row.original._url ? 'cursor-pointer' : '',
                                    isSelectedAutoPinned(block.row.original, block.sectionType)
                                        ? 'sticky top-0 z-10 bg-tabula-accent/5 shadow-[0_1px_0_0_var(--color-tabula-border)]'
                                        : block.sectionType === 'top'
                                          ? 'sticky top-0 z-10 bg-tabula-surface shadow-[0_1px_0_0_var(--color-tabula-border)]'
                                          : block.sectionType === 'bottom'
                                            ? 'sticky bottom-0 z-10 bg-tabula-surface shadow-[0_-1px_0_0_var(--color-tabula-border)]'
                                            : '',
                                    tableController.highlightedRowKey.value === block.row.original._key
                                        ? 'bg-tabula-accent/10 ring-2 ring-inset ring-tabula-accent animate-pulse motion-reduce:animate-none'
                                        : '',
                                    tableController.focusedRowKey.value === block.row.original._key
                                        ? 'bg-tabula-accent/5 ring-1 ring-inset ring-tabula-accent/40'
                                        : '',
                                    getRowFlashType(block.row.original._key) === 'added'
                                        ? 'bg-emerald-50/70 dark:bg-emerald-950/25'
                                        : getRowFlashType(block.row.original._key) === 'updated'
                                          ? 'bg-amber-50/60 dark:bg-amber-950/25'
                                          : '',
                                    fileDropRowKey === block.row.original._key
                                        ? [
                                              'bg-tabula-accent/10 ring-2 ring-inset ring-tabula-accent',
                                              ui?.attachmentDropzone,
                                          ]
                                        : '',
                                    ui?.tr,
                                ]"
                                @click="onRowClick(block.row.original, $event)"
                                @contextmenu="onRowContextMenu(block.row.original, $event)"
                                @dragstart="reorderEnabled && onDragStartRow(block.row.original._key, $event)"
                                @dragenter="onRowDragEnter(block.row.original, $event)"
                                @dragover.capture="onRowDragOverCapture(block.row.original, $event)"
                                @dragover="onRowDragOver(block.row.original, $event)"
                                @dragleave="onRowDragLeave(block.row.original, $event)"
                                @drop.capture="onRowDropCapture"
                                @drop="onRowDrop(block.row.original, $event)"
                                @dragend="draggedRowKey = null; fileDropRowKey = null"
                            >
                                <td
                                    v-if="reorderEnabled"
                                    data-tabula-reorder-cell
                                    aria-roledescription="sortable"
                                    :style="utilityRenderMeta.leadingStyles.reorder"
                                    class="text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-14' : 'w-16',
                                        densityUtilityCellPadding,
                                        utilityRenderMeta.leadingPinClasses.tbody.reorder,
                                        getUnpinnedUtilityRowFormatClass(
                                            block.row.original,
                                            block.sectionType,
                                            utilityRenderMeta.isLeadingPinned.reorder,
                                            firstVisibleRowCellKind === 'reorder',
                                        ),
                                    ]"
                                    @click.stop
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.reorder,
                                                firstVisibleRowCellKind === 'reorder',
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.reorder,
                                                firstVisibleRowCellKind === 'reorder',
                                            )
                                        "
                                    />
                                    <div class="relative z-[1] inline-flex items-center gap-0.5">
                                        <span
                                            :data-tabula-drag-handle="block.row.original._key"
                                            :title="tableController.reorderDisabledReason.value ?? undefined"
                                            class="inline-flex items-center justify-center rounded text-tabula-muted"
                                            :class="[
                                                densityDragHandleSize,
                                                tableController.canReorder.value
                                                    ? 'cursor-grab hover:text-tabula-text active:cursor-grabbing'
                                                    : 'cursor-not-allowed opacity-40',
                                            ]"
                                        >
                                            <component :is="gripIcon" class="h-3.5 w-3.5" />
                                        </span>
                                        <button
                                            type="button"
                                            data-tabula-stop-row-click
                                            :data-tabula-move-up="block.row.original._key"
                                            :disabled="!tableController.canReorder.value || isRowFirst(block.row.original._key)"
                                            :title="tableController.reorderDisabledReason.value ?? undefined"
                                            :aria-label="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'accessibility.move_up',
                                                    {
                                                        key: resolveRowDisplayLabel(
                                                            block.row.original,
                                                            visibleColumnSchemas,
                                                        ),
                                                    },
                                                )
                                            "
                                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                            @click.stop="tableController.moveRow(block.row.original._key, 'up')"
                                        >
                                            <component :is="arrowUpIcon" class="h-3 w-3" />
                                        </button>
                                        <button
                                            type="button"
                                            data-tabula-stop-row-click
                                            :data-tabula-move-down="block.row.original._key"
                                            :disabled="!tableController.canReorder.value || isRowLast(block.row.original._key)"
                                            :title="tableController.reorderDisabledReason.value ?? undefined"
                                            :aria-label="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'accessibility.move_down',
                                                    {
                                                        key: resolveRowDisplayLabel(
                                                            block.row.original,
                                                            visibleColumnSchemas,
                                                        ),
                                                    },
                                                )
                                            "
                                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                            @click.stop="tableController.moveRow(block.row.original._key, 'down')"
                                        >
                                            <component :is="arrowDownIcon" class="h-3 w-3" />
                                        </button>
                                    </div>
                                </td>

                                <td
                                    v-if="rowPinningEnabled"
                                    data-tabula-pin-cell
                                    :style="utilityRenderMeta.leadingStyles.rowPinning"
                                    class="text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-7' : 'w-9',
                                        densityUtilityCellPadding,
                                        utilityRenderMeta.leadingPinClasses.tbody.rowPinning,
                                        getUnpinnedUtilityRowFormatClass(
                                            block.row.original,
                                            block.sectionType,
                                            utilityRenderMeta.isLeadingPinned.rowPinning,
                                            firstVisibleRowCellKind === 'rowPinning',
                                        ),
                                    ]"
                                    @click.stop
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.rowPinning,
                                                firstVisibleRowCellKind === 'rowPinning',
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.rowPinning,
                                                firstVisibleRowCellKind === 'rowPinning',
                                            )
                                        "
                                    />
                                    <button
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-pin-btn="block.row.original._key"
                                        :aria-pressed="isRowPinned(block.row.original._key)"
                                        :aria-label="
                                            translate(
                                                tableController.schema.value,
                                                plugin.t,
                                                isRowPinned(block.row.original._key) ? 'pin.unpin' : 'pin.top',
                                            )
                                        "
                                        class="relative z-[1] inline-flex items-center justify-center rounded transition-colors"
                                        :class="[
                                            densityUtilityButtonSize,
                                            isRowPinned(block.row.original._key)
                                                ? 'bg-tabula-accent/15 text-tabula-accent'
                                                : 'text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text',
                                        ]"
                                        @click.stop="onTogglePinRow(block.row.original._key)"
                                    >
                                        <component :is="pinIcon" class="h-3.5 w-3.5" />
                                    </button>
                                </td>

                                <td
                                    v-if="selectionEnabled"
                                    data-tabula-select-cell
                                    :style="utilityRenderMeta.leadingStyles.selection"
                                    class="whitespace-nowrap text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-8' : 'w-10',
                                        densitySelectionCellPadding,
                                        utilityRenderMeta.leadingPinClasses.tbody.selection,
                                        getUnpinnedUtilityRowFormatClass(
                                            block.row.original,
                                            block.sectionType,
                                            utilityRenderMeta.isLeadingPinned.selection,
                                            firstVisibleRowCellKind === 'selection',
                                        ),
                                    ]"
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.selection,
                                                firstVisibleRowCellKind === 'selection',
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.selection,
                                                firstVisibleRowCellKind === 'selection',
                                            )
                                        "
                                    />
                                    <div class="relative z-[1] inline-flex items-center justify-center gap-1">
                                        <input
                                            type="checkbox"
                                            :checked="tableController.isRowSelected(block.row.original)"
                                            :disabled="!tableController.isRowSelectable(block.row.original)"
                                            :title="tableController.getRowDisabledReason(block.row.original) ?? undefined"
                                            :aria-label="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'accessibility.select_row',
                                                    {
                                                        key: resolveRowDisplayLabel(
                                                            block.row.original,
                                                            visibleColumnSchemas,
                                                        ),
                                                    },
                                                )
                                            "
                                            data-tabula-stop-row-click
                                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                            @click.stop
                                            @change="tableController.toggleRowSelection(block.row.original)"
                                        />
                                        <button
                                            v-if="
                                                tableController.ai?.canDiagnose.value &&
                                                !tableController.isRowSelectable(block.row.original)
                                            "
                                            type="button"
                                            data-tabula-stop-row-click
                                            data-tabula-ai-diagnose-row-selection
                                            :data-tabula-ai-row-key="block.row.original._key"
                                            :aria-label="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'ai.diagnose_row_selection_label',
                                                )
                                            "
                                            :title="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'ai.diagnose_row_selection_label',
                                                )
                                            "
                                            class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface text-[11px] font-semibold text-tabula-muted hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @click.stop="onDiagnoseRowSelection(block.row.original)"
                                        >
                                            <span aria-hidden="true">?</span>
                                        </button>
                                    </div>
                                </td>

                                <td
                                    v-if="expandingEnabled"
                                    data-tabula-expand-cell
                                    :style="utilityRenderMeta.leadingStyles.expanding"
                                    class="text-center align-middle"
                                    :class="[
                                        isMinimal ? 'w-8' : 'w-10',
                                        densityUtilityCellPadding,
                                        utilityRenderMeta.leadingPinClasses.tbody.expanding,
                                        getUnpinnedUtilityRowFormatClass(
                                            block.row.original,
                                            block.sectionType,
                                            utilityRenderMeta.isLeadingPinned.expanding,
                                            firstVisibleRowCellKind === 'expanding',
                                        ),
                                    ]"
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.expanding,
                                                firstVisibleRowCellKind === 'expanding',
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isLeadingPinned.expanding,
                                                firstVisibleRowCellKind === 'expanding',
                                            )
                                        "
                                    />
                                    <button
                                        v-if="block.row.original._expandable !== false"
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-expand-btn="block.row.original._key"
                                        :aria-expanded="isRowDetailOpen(block.row.original)"
                                        :aria-label="
                                            isRowDetailOpen(block.row.original)
                                                ? translate(
                                                      tableController.schema.value,
                                                      plugin.t,
                                                      'accessibility.collapse_row',
                                                  )
                                                : translate(
                                                      tableController.schema.value,
                                                      plugin.t,
                                                      'accessibility.expand_row',
                                                  )
                                        "
                                        class="relative z-[1] inline-flex items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        :class="densityUtilityButtonSize"
                                        @click.stop="onToggleRowDetail(block.row.original)"
                                        @mouseenter="onHoverRowDetail(block.row.original)"
                                    >
                                        <component
                                            :is="isRowDetailOpen(block.row.original) ? chevronDownIcon : chevronRightIcon"
                                            class="h-4 w-4"
                                            :class="
                                                !isRowDetailOpen(block.row.original)
                                                    ? 'rtl:rotate-180'
                                                    : ''
                                            "
                                            aria-hidden="true"
                                        />
                                    </button>
                                </td>

                                <td
                                    v-for="(cell, cellIndex) in block.row.getVisibleCells()"
                                    :key="cell.id"
                                    :data-tabula-cell="cell.column.id"
                                    :data-tabula-pin-edge="columnRenderMeta.get(cell.column.id)?.pinEdge"
                                    :data-tabula-cell-format-rules="getCellFormatRulesAttr(block.row.original._key, cell.column.id)"
                                    :data-tabula-cell-selected="isCellSelected(block.row.original._key, cell.column.id) ? 'true' : undefined"
                                    :data-tabula-cell-active="isCellActive(block.row.original._key, cell.column.id) ? 'true' : undefined"
                                    :data-tabula-fill-preview="isCellFillPreview(block.row.original._key, cell.column.id) ? 'true' : undefined"
                                    :data-tabula-find-match="isCellFindMatch(block.row.original._key, cell.column.id) ? 'true' : undefined"
                                    :data-tabula-find-active="isCellFindActive(block.row.original._key, cell.column.id) ? 'true' : undefined"
                                    :title="getCellTooltip(block.row.original, cell.column.id)"
                                    :style="
                                        activeRangeBounds && (activeRangeBounds.rowCount > 1 || activeRangeBounds.colCount > 1)
                                            ? [
                                                  columnRenderMeta.get(cell.column.id)?.leafStyle,
                                                  getSpreadsheetCellStyle(block.row.original._key, cell.column.id),
                                              ]
                                            : columnRenderMeta.get(cell.column.id)?.leafStyle
                                    "
                                    class="align-middle"
                                    :class="[
                                        densityCellPadding,
                                        resolveCellWrapClass(cell.column.id),
                                        columnRenderMeta.get(cell.column.id)?.alignClass ?? '',
                                        columnRenderMeta.get(cell.column.id)?.tbodyPinClass ?? '',
                                        !(columnRenderMeta.get(cell.column.id)?.isPinned ?? false) &&
                                        (getCellCommentIndicator(block.row.original, cell.column.id) !== null ||
                                            shouldShowFillHandle(block.row.original._key, cell.column.id))
                                            ? 'relative'
                                            : '',
                                        getUnpinnedDataCellFormattingClass(
                                            block.row.original,
                                            cell.column.id,
                                            block.sectionType,
                                            columnRenderMeta.get(cell.column.id)?.isPinned ?? false,
                                            firstVisibleRowCellKind === 'data' && cellIndex === 0,
                                        ),
                                        getSpreadsheetCellClasses(block.row.original._key, cell.column.id),
                                        ui?.td,
                                    ]"
                                    @pointerdown="onGridCellPointerDown($event, block.row.original._key, cell.column.id)"
                                    @pointerenter="onGridCellPointerEnter(block.row.original._key, cell.column.id)"
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                columnRenderMeta.get(cell.column.id)?.isPinned ?? false,
                                                firstVisibleRowCellKind === 'data' && cellIndex === 0,
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                columnRenderMeta.get(cell.column.id)?.isPinned ?? false,
                                                firstVisibleRowCellKind === 'data' && cellIndex === 0,
                                            )
                                        "
                                    />
                                    <button
                                        v-if="getCellCommentIndicator(block.row.original, cell.column.id)"
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-cell-comment-indicator="cell.column.id"
                                        :data-tabula-cell-comment-state="
                                            getCellCommentIndicator(block.row.original, cell.column.id)!.unresolved > 0
                                                ? 'unresolved'
                                                : 'resolved'
                                        "
                                        :aria-label="
                                            getCellCommentLabel(
                                                cell.column.id,
                                                getCellCommentIndicator(block.row.original, cell.column.id)!.total,
                                                getCellCommentIndicator(block.row.original, cell.column.id)!.unresolved,
                                            )
                                        "
                                        :title="
                                            getCellCommentLabel(
                                                cell.column.id,
                                                getCellCommentIndicator(block.row.original, cell.column.id)!.total,
                                                getCellCommentIndicator(block.row.original, cell.column.id)!.unresolved,
                                            )
                                        "
                                        class="group absolute end-0 top-0 z-[2] inline-flex min-h-6 min-w-6 items-start justify-end rounded-es-sm focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click.stop="onOpenCellCommentPopover($event, block.row.original._key, cell.column.id)"
                                    >
                                        <svg
                                            viewBox="0 0 10 10"
                                            class="h-2.5 w-2.5 rtl:-scale-x-100"
                                            :class="
                                                getCellCommentIndicator(block.row.original, cell.column.id)!.unresolved > 0
                                                    ? 'text-amber-500 dark:text-amber-400'
                                                    : 'text-slate-400 dark:text-slate-500'
                                            "
                                            fill="currentColor"
                                            aria-hidden="true"
                                        >
                                            <polygon points="0,0 10,0 10,10" />
                                        </svg>
                                        <span
                                            v-if="getCellCommentIndicator(block.row.original, cell.column.id)!.unread"
                                            data-tabula-cell-comment-unread
                                            class="pointer-events-none absolute end-0.5 top-0.5 h-1.5 w-1.5 rounded-full bg-tabula-accent"
                                            aria-hidden="true"
                                        />
                                    </button>
                                    <div
                                        class="relative z-[1] flex items-center"
                                        :class="
                                            columnRenderMeta.get(cell.column.id)?.isPinned
                                                ? [getCellSurfaceClass(block.row.original, cell.column.id), 'rounded px-1.5 py-0.5']
                                                : ''
                                        "
                                    >
                                        <div
                                            class="flex min-w-0 flex-1 flex-wrap items-center"
                                            :inert="isRefetchingRows"
                                            :aria-hidden="isRefetchingRows ? 'true' : undefined"
                                            :class="[
                                                isMinimal ? 'gap-1' : 'gap-1.5',
                                                isRefetchingRows
                                                    ? 'pointer-events-none select-none opacity-0'
                                                    : '',
                                            ]"
                                        >
                                            <template
                                                v-for="ind in getCellIndicators(block.row.original._key, cell.column.id, cellIndex === 0)"
                                                :key="ind.key"
                                            >
                                                <span
                                                    v-if="ind.indicator.type === 'dot'"
                                                    data-tabula-format-indicator="dot"
                                                    class="h-2 w-2 shrink-0 rounded-full"
                                                    :class="resolveFormattingDotClasses(ind.style)"
                                                    aria-hidden="true"
                                                />
                                                <span
                                                    v-else-if="ind.indicator.type === 'icon'"
                                                    data-tabula-format-indicator="icon"
                                                    class="inline-flex shrink-0 items-center"
                                                    aria-hidden="true"
                                                >
                                                    <component
                                                        :is="resolveIcon(ind.indicator.icon ?? 'alertCircle', plugin.icons)"
                                                        class="h-3.5 w-3.5 shrink-0"
                                                    />
                                                </span>
                                                <span
                                                    v-else-if="ind.indicator.type === 'badge'"
                                                    data-tabula-format-indicator="badge"
                                                    class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                                                    :class="resolveFormattingBadgeClasses(ind.style)"
                                                >
                                                    {{ ind.indicator.label }}
                                                </span>
                                            </template>

                                            <div
                                                data-tabula-cell-content
                                                v-bind="getCellContentBindings(block.row.original, cell.column.id)"
                                                class="min-w-0 flex-1"
                                                :class="
                                                    lockedByOtherKeys.has(block.row.original._key)
                                                        ? 'pointer-events-none opacity-65'
                                                        : ''
                                                "
                                            >
                                                <slot
                                                    v-if="getCellSlot(cell.column.id)"
                                                    :name="`cell-${cell.column.id}`"
                                                    :row="block.row.original"
                                                    :value="cell.getValue()"
                                                    :cell="cell"
                                                    :column="columnRenderMeta.get(cell.column.id)?.schema ?? resolveColumnSchema(cell.column)"
                                                    :invoke="getRowCellInvoker(tableController, block.row.original, cell.column.id)"
                                                />
                                                <component
                                                    :is="columnRenderMeta.get(cell.column.id)?.component ?? tableController.resolveCellComponent(resolveColumnSchema(cell.column))"
                                                    v-else
                                                    v-bind="buildCellProps(cell, columnRenderMeta.get(cell.column.id)?.schema)"
                                                />
                                            </div>

                                            <div
                                                v-if="getCellComparison(block.row.original, cell.column.id)"
                                                class="inline-flex shrink-0 flex-wrap items-center gap-1"
                                            >
                                                <TableVarianceBadge
                                                    :comparison="getCellComparison(block.row.original, cell.column.id)!"
                                                    :column="columnRenderMeta.get(cell.column.id)?.schema ?? resolveColumnSchema(cell.column)"
                                                    :schema="tableController.schema.value"
                                                    :meta="tableController.comparisonMeta.value"
                                                    :currency="resolveCellComparisonCurrency(block.row.original, cell.column.id)"
                                                    variant="cell"
                                                    :ui="ui"
                                                />
                                                <TableComparisonSparkline
                                                    v-if="resolveComparisonSparkline(getCellComparison(block.row.original, cell.column.id))"
                                                    :sparkline="resolveComparisonSparkline(getCellComparison(block.row.original, cell.column.id))!"
                                                    :sentiment="resolveComparisonSentiment(getCellComparison(block.row.original, cell.column.id))"
                                                    :column="columnRenderMeta.get(cell.column.id)?.schema ?? resolveColumnSchema(cell.column)"
                                                    :schema="tableController.schema.value"
                                                />
                                            </div>

                                            <span
                                                v-if="
                                                    cellIndex === 0 &&
                                                    isSelectedAutoPinned(block.row.original, block.sectionType)
                                                "
                                                data-tabula-selected-pin-badge
                                                class="inline-flex shrink-0 items-center rounded-full border border-tabula-accent/30 bg-tabula-accent/10 px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent"
                                            >
                                                {{
                                                    translate(
                                                        tableController.schema.value,
                                                        plugin.t,
                                                        'pin.selected_badge',
                                                    )
                                                }}
                                            </span>

                                            <span
                                                v-if="cellIndex === 0 && visibleLockBadges.has(block.row.original._key)"
                                                :data-tabula-row-lock="block.row.original._key"
                                                class="inline-flex shrink-0 items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200"
                                            >
                                                <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                                                <span>{{ visibleLockBadges.get(block.row.original._key) }}</span>
                                            </span>

                                            <button
                                                v-if="cellIndex === 0 && getRowCommentsBadge(block.row.original)"
                                                type="button"
                                                data-tabula-stop-row-click
                                                :data-tabula-row-comment-badge="block.row.original._key"
                                                :aria-label="
                                                    getRowCommentLabel(
                                                        getRowCommentsBadge(block.row.original)!.total,
                                                        getRowCommentsBadge(block.row.original)!.unresolved,
                                                    )
                                                "
                                                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center gap-1 rounded-full border px-1.5 py-0.5 text-[11px] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                :class="
                                                    getRowCommentsBadge(block.row.original)!.unresolved > 0
                                                        ? 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200 dark:hover:bg-amber-950/80'
                                                        : 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted hover:text-tabula-text'
                                                "
                                                @click.stop="onOpenRowComments(block.row.original._key)"
                                            >
                                                <component :is="messageSquareIcon" class="h-3 w-3 shrink-0" />
                                                <span
                                                    v-if="getRowCommentsBadge(block.row.original)!.unread"
                                                    data-tabula-row-comment-unread
                                                    class="h-1.5 w-1.5 shrink-0 rounded-full bg-tabula-accent"
                                                    aria-hidden="true"
                                                />
                                                <span>{{ getRowCommentsBadge(block.row.original)!.total }}</span>
                                            </button>

                                            <template v-if="cellIndex === 0 && getRowHygieneBadge(block.row.original)">
                                                <button
                                                    v-if="canOpenHygieneDrawer"
                                                    type="button"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-hygiene-badge="block.row.original._key"
                                                    :data-tabula-hygiene-severity="getRowHygieneBadge(block.row.original)!.severity"
                                                    :aria-label="getRowHygieneLabel(getRowHygieneBadge(block.row.original)!)"
                                                    :title="getRowHygieneTooltip(getRowHygieneBadge(block.row.original)!)"
                                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center gap-1 rounded-full border px-1.5 py-0.5 text-[11px] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    :class="[
                                                        getRowHygieneClasses(getRowHygieneBadge(block.row.original)!.severity),
                                                        ui?.hygieneBadge,
                                                    ]"
                                                    @click.stop="onOpenRowHygiene(getRowHygieneBadge(block.row.original)!)"
                                                >
                                                    <component
                                                        :is="getRowHygieneIcon(getRowHygieneBadge(block.row.original)!)"
                                                        class="h-3 w-3 shrink-0"
                                                    />
                                                    <span
                                                        v-if="getRowHygieneBadge(block.row.original)!.issue_count > 0"
                                                        class="whitespace-nowrap"
                                                    >
                                                        {{ getRowHygieneBadge(block.row.original)!.issue_count }} {{ getRowHygieneBadge(block.row.original)!.issue_count === 1 ? 'issue' : 'issues' }}
                                                    </span>
                                                </button>
                                                <span
                                                    v-else
                                                    role="img"
                                                    :data-tabula-hygiene-badge="block.row.original._key"
                                                    :data-tabula-hygiene-severity="getRowHygieneBadge(block.row.original)!.severity"
                                                    :aria-label="getRowHygieneLabel(getRowHygieneBadge(block.row.original)!)"
                                                    :title="getRowHygieneTooltip(getRowHygieneBadge(block.row.original)!)"
                                                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center gap-1 rounded-full border px-1.5 py-0.5 text-[11px] font-medium"
                                                    :class="[
                                                        getRowHygieneClasses(getRowHygieneBadge(block.row.original)!.severity),
                                                        ui?.hygieneBadge,
                                                    ]"
                                                >
                                                    <component
                                                        :is="getRowHygieneIcon(getRowHygieneBadge(block.row.original)!)"
                                                        class="h-3 w-3 shrink-0"
                                                    />
                                                    <span
                                                        v-if="getRowHygieneBadge(block.row.original)!.issue_count > 0"
                                                        class="whitespace-nowrap"
                                                    >
                                                        {{ getRowHygieneBadge(block.row.original)!.issue_count }} {{ getRowHygieneBadge(block.row.original)!.issue_count === 1 ? 'issue' : 'issues' }}
                                                    </span>
                                                </span>
                                            </template>
                                        </div>
                                        <div
                                            v-if="isRefetchingRows"
                                            data-tabula-cell-skeleton
                                            aria-hidden="true"
                                            class="pointer-events-none absolute inset-x-1 top-1/2 h-3.5 -translate-y-1/2 animate-pulse motion-reduce:animate-none rounded bg-slate-200/80 dark:bg-slate-700/70"
                                        />
                                    </div>
                                    <template v-if="shouldShowFillHandle(block.row.original._key, cell.column.id)">
                                        <button
                                            type="button"
                                            data-tabula-fill-handle
                                            data-tabula-stop-row-click
                                            aria-haspopup="menu"
                                            :aria-expanded="isFillMenuOpen"
                                            aria-label="Fill handle — drag to fill adjacent cells or open fill menu"
                                            title="Drag to fill adjacent cells, or press Enter/click for Fill Down / Fill Right"
                                            class="absolute end-0 bottom-0 z-[3] flex h-6 w-6 cursor-crosshair items-end justify-end rounded-ss-sm bg-transparent focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                                            @pointerdown.stop="onFillHandlePointerDown($event)"
                                            @click.stop="onFillHandleClick"
                                            @keydown="onFillHandleKeydown"
                                        >
                                            <span
                                                aria-hidden="true"
                                                class="block h-3 w-3 rounded-ss-sm border border-tabula-surface bg-tabula-accent"
                                            />
                                        </button>
                                        <div
                                            v-if="isFillMenuOpen"
                                            data-tabula-fill-menu
                                            data-tabula-stop-row-click
                                            role="menu"
                                            aria-label="Fill options"
                                            class="absolute end-0 bottom-6 z-[4] flex min-w-36 flex-col rounded-md border border-tabula-border bg-tabula-surface py-1 text-xs shadow-lg"
                                            @click.stop
                                            @pointerdown.stop
                                            @keydown="handleFillMenuKeydown"
                                        >
                                            <button
                                                type="button"
                                                role="menuitem"
                                                data-tabula-fill-down
                                                class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                                                @click.stop="onFillAction('down')"
                                            >
                                                <span>Fill Down</span>
                                                <kbd dir="ltr" class="font-mono text-[10px] text-tabula-muted">Ctrl+D</kbd>
                                            </button>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                data-tabula-fill-right
                                                class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                                                @click.stop="onFillAction('right')"
                                            >
                                                <span>Fill Right</span>
                                                <kbd dir="ltr" class="font-mono text-[10px] text-tabula-muted">Ctrl+R</kbd>
                                            </button>
                                        </div>
                                    </template>
                                </td>

                                <td
                                    v-if="rowActionsEnabled"
                                    data-tabula-row-actions
                                    :style="utilityRenderMeta.rowActionsStyle"
                                    class="whitespace-nowrap text-end align-middle"
                                    :class="[
                                        densityCellPadding,
                                        isRowActionsMenuOpen(block.row.original._key)
                                            ? utilityRenderMeta.rowActionsTbodyMenuOpenPinClass
                                            : utilityRenderMeta.rowActionsPinClasses.tbody,
                                        getUnpinnedUtilityRowFormatClass(
                                            block.row.original,
                                            block.sectionType,
                                            utilityRenderMeta.isRowActionsPinned,
                                            firstVisibleRowCellKind === 'rowActions',
                                        ),
                                        ui?.td,
                                    ]"
                                >
                                    <span
                                        v-if="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isRowActionsPinned,
                                                firstVisibleRowCellKind === 'rowActions',
                                            )
                                        "
                                        aria-hidden="true"
                                        data-tabula-row-format-layer
                                        class="pointer-events-none absolute inset-0 z-0"
                                        :class="
                                            getPinnedRowFormatLayerClass(
                                                block.row.original,
                                                utilityRenderMeta.isRowActionsPinned,
                                                firstVisibleRowCellKind === 'rowActions',
                                            )
                                        "
                                    />
                                    <div v-if="slots['row-actions']" class="relative z-[1]">
                                        <slot
                                            name="row-actions"
                                            :row="block.row.original"
                                            :actions="getVisibleRowActions(block.row.original)"
                                            :trigger="triggerRowAction"
                                        />
                                    </div>
                                    <div
                                        v-else-if="rowActionsMenuEnabled"
                                        class="relative z-[1] inline-flex items-center justify-end"
                                    >
                                        <div
                                            v-if="
                                                getFlattenedRowActions(block.row.original).length > 0 ||
                                                rowHistoryActionEnabled
                                            "
                                            data-tabula-row-action-group
                                            class="relative inline-block"
                                        >
                                            <button
                                                type="button"
                                                data-tabula-stop-row-click
                                                data-tabula-action-menu
                                                :data-tabula-row-actions-menu="block.row.original._key"
                                                :disabled="
                                                    getFlattenedRowActions(block.row.original).length > 0 &&
                                                    lockedByOtherKeys.has(block.row.original._key)
                                                "
                                                aria-haspopup="menu"
                                                :aria-expanded="
                                                    openRowActionsMenuKey === block.row.original._key
                                                "
                                                :aria-label="rowActionsMenuLabel"
                                                class="inline-flex items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                :class="densityRowActionButtonClasses"
                                                @click.stop="toggleRowActionsMenu(block.row.original._key)"
                                                @keydown="
                                                    handleMenuTriggerKeydown($event, {
                                                        isOpen:
                                                            openRowActionsMenuKey ===
                                                            block.row.original._key,
                                                        open: () => {
                                                            openRowGroupKey = null
                                                            openRowActionsMenuKey =
                                                                block.row.original._key
                                                        },
                                                        close: () => {
                                                            openRowActionsMenuKey = null
                                                        },
                                                        waitForRender: nextTick,
                                                    })
                                                "
                                            >
                                                <template
                                                    v-if="
                                                        tableController.schema.value.row_actions_menu
                                                            ?.trigger_style === 'button'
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
                                                v-if="openRowActionsMenuKey === block.row.original._key"
                                                role="menu"
                                                class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start shadow-lg"
                                                @keydown="
                                                    handleMenuKeydown($event, () => {
                                                        openRowActionsMenuKey = null
                                                    })
                                                "
                                            >
                                                <button
                                                    v-for="child in getFlattenedRowActions(block.row.original)"
                                                    :key="child.key"
                                                    type="button"
                                                    role="menuitem"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-action="child.key"
                                                    :disabled="
                                                        lockedByOtherKeys.has(block.row.original._key) ||
                                                        resolveRowActionDisabledReason(
                                                            child,
                                                            block.row.original,
                                                        ) !== null
                                                    "
                                                    :title="
                                                        resolveRowActionDisabledReason(
                                                            child,
                                                            block.row.original,
                                                        ) ?? undefined
                                                    "
                                                    class="flex w-full items-center gap-2 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                                    :class="[
                                                        child.variant === 'danger'
                                                            ? 'text-tabula-danger'
                                                            : '',
                                                        densityRowActionMenuItemPadding,
                                                    ]"
                                                    @click.stop="triggerRowAction(child, block.row.original)"
                                                >
                                                    <span>{{
                                                        resolveRowActionLabel(child, block.row.original)
                                                    }}</span>
                                                </button>
                                                <button
                                                    v-if="rowHistoryActionEnabled"
                                                    type="button"
                                                    role="menuitem"
                                                    data-tabula-stop-row-click
                                                    data-tabula-row-history="true"
                                                    class="flex w-full items-center gap-2 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    :class="densityRowActionMenuItemPadding"
                                                    @click.stop="onOpenRowHistory(block.row.original._key)"
                                                >
                                                    <component :is="clockIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                                                    <span>{{
                                                        translate(
                                                            tableController.schema.value,
                                                            plugin.t,
                                                            'history.view_history',
                                                        )
                                                    }}</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div
                                        v-else
                                        class="relative z-[1] inline-flex items-center justify-end"
                                        :class="densityRowActionGroupGap"
                                    >
                                        <template
                                            v-for="action in getVisibleRowActions(block.row.original)"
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
                                                    :disabled="lockedByOtherKeys.has(block.row.original._key)"
                                                    aria-haspopup="menu"
                                                    :aria-expanded="
                                                        openRowGroupKey ===
                                                        rowGroupMenuId(block.row.original._key, action.key)
                                                    "
                                                    :aria-label="action.label"
                                                    class="inline-flex items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                    :class="densityRowActionButtonClasses"
                                                    @click.stop="
                                                        toggleRowActionGroup(block.row.original._key, action.key)
                                                    "
                                                    @keydown="
                                                        handleMenuTriggerKeydown($event, {
                                                            isOpen:
                                                                openRowGroupKey ===
                                                                rowGroupMenuId(
                                                                    block.row.original._key,
                                                                    action.key,
                                                                ),
                                                            open: () => {
                                                                openRowActionsMenuKey = null
                                                                openRowGroupKey = rowGroupMenuId(
                                                                    block.row.original._key,
                                                                    action.key,
                                                                )
                                                            },
                                                            close: () => {
                                                                openRowGroupKey = null
                                                            },
                                                            waitForRender: nextTick,
                                                        })
                                                    "
                                                >
                                                    <template v-if="isEllipsisGroup(action)">
                                                        <component
                                                            :is="moreHorizontalIcon"
                                                            class="h-3.5 w-3.5"
                                                        />
                                                        <span class="sr-only">{{ action.label }}</span>
                                                    </template>
                                                    <template
                                                        v-else-if="action.trigger_style === 'button'"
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
                                                        <span class="sr-only">{{ action.label }}</span>
                                                    </template>
                                                </button>

                                                <div
                                                    v-if="
                                                        openRowGroupKey ===
                                                        rowGroupMenuId(block.row.original._key, action.key)
                                                    "
                                                    role="menu"
                                                    class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start shadow-lg"
                                                    @keydown="
                                                        handleMenuKeydown($event, () => {
                                                            openRowGroupKey = null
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
                                                            lockedByOtherKeys.has(
                                                                block.row.original._key,
                                                            ) ||
                                                            resolveRowActionDisabledReason(
                                                                child,
                                                                block.row.original,
                                                            ) !== null
                                                        "
                                                        :title="
                                                            resolveRowActionDisabledReason(
                                                                child,
                                                                block.row.original,
                                                            ) ?? undefined
                                                        "
                                                        class="flex w-full items-center gap-2 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                                        :class="[
                                                            child.variant === 'danger'
                                                                ? 'text-tabula-danger'
                                                                : '',
                                                            densityRowActionMenuItemPadding,
                                                        ]"
                                                        @click.stop="triggerRowAction(child, block.row.original)"
                                                    >
                                                        <span>{{
                                                            resolveRowActionLabel(child, block.row.original)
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
                                                    lockedByOtherKeys.has(
                                                        block.row.original._key,
                                                    ) ||
                                                    resolveRowActionDisabledReason(
                                                        action,
                                                        block.row.original,
                                                    ) !== null
                                                "
                                                :aria-label="
                                                    action.icon_only
                                                        ? resolveRowActionLabel(action, block.row.original)
                                                        : undefined
                                                "
                                                :title="
                                                    resolveRowActionDisabledReason(
                                                        action,
                                                        block.row.original,
                                                    ) ??
                                                    (action.icon_only
                                                        ? resolveRowActionLabel(action, block.row.original)
                                                        : undefined)
                                                "
                                                class="inline-flex items-center justify-center gap-1 rounded border font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                :class="[
                                                    ACTION_VARIANT_CLASSES[action.variant],
                                                    densityRowActionButtonClasses,
                                                ]"
                                                @click.stop="triggerRowAction(action, block.row.original)"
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
                                                    resolveRowActionLabel(action, block.row.original)
                                                }}</span>
                                            </button>
                                        </template>
                                        <button
                                            v-if="rowHistoryActionEnabled"
                                            type="button"
                                            data-tabula-stop-row-click
                                            data-tabula-row-history="true"
                                            :aria-label="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'history.view_history',
                                                )
                                            "
                                            :title="
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'history.view_history',
                                                )
                                            "
                                            class="inline-flex items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                                            :class="densityRowActionButtonClasses"
                                            @click.stop="onOpenRowHistory(block.row.original._key)"
                                        >
                                            <component :is="clockIcon" class="h-3.5 w-3.5 shrink-0" />
                                            <span>{{
                                                translate(
                                                    tableController.schema.value,
                                                    plugin.t,
                                                    'history.view_history',
                                                )
                                            }}</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>

                            <tr
                                v-if="
                                    expandingEnabled &&
                                    !isSlideOverDetail &&
                                    isRowExpandedInGrid(block.row.original._key)
                                "
                                :data-tabula-expanded-row="block.row.original._key"
                                class="bg-tabula-surface-subtle/50"
                            >
                                <td :colspan="visibleColumnCount" :class="densityExpandedRowPadding">
                                    <div
                                        class="sticky start-0 max-w-full"
                                        :style="
                                            containerClientWidth > 0
                                                ? { maxWidth: `${Math.max(0, containerClientWidth - 32)}px` }
                                                : undefined
                                        "
                                    >
                                        <TableExpandableRow
                                            :table="tableController"
                                            :row="block.row.original"
                                            :components="components"
                                            :ui="ui"
                                        >
                                            <template v-if="slots['row-detail']" #row-detail="slotProps">
                                                <slot name="row-detail" v-bind="slotProps" />
                                            </template>
                                        </TableExpandableRow>
                                    </div>
                                </td>
                            </tr>
                        </template>

                        <tr
                            v-else-if="block.kind === 'skeleton'"
                            aria-hidden="true"
                            :data-tabula-skeleton-row="block.skeletonKind === 'empty' ? 'true' : undefined"
                            :data-tabula-load-more-skeleton="block.skeletonKind === 'append' ? 'true' : undefined"
                            :data-tabula-virtual-skeleton="block.skeletonKind === 'virtual' ? 'true' : undefined"
                            :data-tabula-virtual-index="block.skeletonKind === 'virtual' ? block.index : undefined"
                            :style="
                                block.skeletonKind === 'virtual'
                                    ? { height: `${effectiveRowHeight}px` }
                                    : undefined
                            "
                        >
                            <td
                                v-if="reorderEnabled"
                                :style="utilityRenderMeta.leadingStyles.reorder"
                                :class="[
                                    isMinimal ? 'w-14' : 'w-16',
                                    densityUtilityCellPadding,
                                    utilityRenderMeta.leadingPinClasses.tbody.reorder,
                                ]"
                            >
                                <div class="mx-auto h-4 w-6 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
                            </td>
                            <td
                                v-if="rowPinningEnabled"
                                :style="utilityRenderMeta.leadingStyles.rowPinning"
                                :class="[
                                    isMinimal ? 'w-7' : 'w-9',
                                    densityUtilityCellPadding,
                                    utilityRenderMeta.leadingPinClasses.tbody.rowPinning,
                                ]"
                            >
                                <div class="mx-auto h-4 w-4 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
                            </td>
                            <td
                                v-if="selectionEnabled"
                                :style="utilityRenderMeta.leadingStyles.selection"
                                :class="[
                                    isMinimal ? 'w-8' : 'w-10',
                                    densitySelectionCellPadding,
                                    utilityRenderMeta.leadingPinClasses.tbody.selection,
                                ]"
                            >
                                <div class="mx-auto h-4 w-4 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
                            </td>
                            <td
                                v-if="expandingEnabled"
                                :style="utilityRenderMeta.leadingStyles.expanding"
                                :class="[
                                    isMinimal ? 'w-8' : 'w-10',
                                    densityUtilityCellPadding,
                                    utilityRenderMeta.leadingPinClasses.tbody.expanding,
                                ]"
                            >
                                <div class="mx-auto h-4 w-4 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
                            </td>
                            <td
                                v-for="(col, colIdx) in visibleLeafColumns"
                                :key="`${block.id}-${col.id}`"
                                :data-tabula-pin-edge="columnRenderMeta.get(col.id)?.pinEdge"
                                :style="columnRenderMeta.get(col.id)?.leafStyle"
                                class="align-middle"
                                :class="[densityCellPadding, columnRenderMeta.get(col.id)?.tbodyPinClass ?? '', ui?.td]"
                            >
                                <div
                                    class="h-4 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60"
                                    :class="getSkeletonBarWidthClass(block.index, colIdx)"
                                />
                            </td>
                            <td
                                v-if="rowActionsEnabled"
                                :style="utilityRenderMeta.rowActionsStyle"
                                class="whitespace-nowrap text-end align-middle"
                                :class="[densityCellPadding, utilityRenderMeta.rowActionsPinClasses.tbody, ui?.td]"
                            >
                                <div class="ms-auto h-4 w-14 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
                            </td>
                        </tr>
                    </template>

                    <tr
                        v-if="isGroupsTruncated"
                        data-tabula-groups-truncated
                        class="bg-tabula-surface-subtle/40 text-xs text-tabula-muted"
                    >
                        <td :colspan="visibleColumnCount" class="px-4 py-2 text-start">
                            <span role="status">
                                {{
                                    translate(
                                        tableController.schema.value,
                                        plugin.t,
                                        'grouping.truncated_notice',
                                        { count: totalLeafGroupCount },
                                    )
                                }}
                            </span>
                        </td>
                    </tr>
                </template>
            </tbody>

            <tfoot
                v-if="hasSummaries"
                ref="tfootEl"
                data-tabula-tfoot
                class="text-xs font-semibold text-tabula-text"
                :class="[
                    isMinimal
                        ? [
                              '[&>tr:first-child>td]:border-t [&>tr:first-child>td]:border-tabula-border/50',
                              effectiveMaxHeight ? 'bg-tabula-surface' : 'bg-transparent',
                          ]
                        : [
                              '[&>tr:first-child>td]:border-t-2 [&>tr:first-child>td]:border-tabula-border',
                              effectiveMaxHeight ? 'bg-tabula-surface-subtle' : 'bg-tabula-surface-subtle/80',
                          ],
                    effectiveMaxHeight ? 'sticky bottom-0 z-20' : '',
                    ui?.tfoot,
                ]"
            >
                <tr>
                    <td
                        v-if="reorderEnabled"
                        :style="utilityRenderMeta.leadingStyles.reorder"
                        :class="[
                            densityUtilitySummaryPadding,
                            utilityRenderMeta.leadingPinClasses.tfoot.reorder,
                        ]"
                    />
                    <td
                        v-if="rowPinningEnabled"
                        :style="utilityRenderMeta.leadingStyles.rowPinning"
                        :class="[
                            densityUtilitySummaryPadding,
                            utilityRenderMeta.leadingPinClasses.tfoot.rowPinning,
                        ]"
                    />
                    <td
                        v-if="selectionEnabled"
                        :style="utilityRenderMeta.leadingStyles.selection"
                        :class="[
                            densitySelectionSummaryPadding,
                            utilityRenderMeta.leadingPinClasses.tfoot.selection,
                        ]"
                    />
                    <td
                        v-if="expandingEnabled"
                        :style="utilityRenderMeta.leadingStyles.expanding"
                        :class="[
                            densityUtilitySummaryPadding,
                            utilityRenderMeta.leadingPinClasses.tfoot.expanding,
                        ]"
                    />
                    <td
                        v-for="col in visibleLeafColumns"
                        :key="`summary-${col.id}`"
                        :data-tabula-summary-cell="col.id"
                        :data-tabula-pin-edge="columnRenderMeta.get(col.id)?.pinEdge"
                        :style="columnRenderMeta.get(col.id)?.leafStyle"
                        class="align-top"
                        :class="[
                            densitySummaryPadding,
                            columnRenderMeta.get(col.id)?.alignClass ?? '',
                            columnRenderMeta.get(col.id)?.tfootPinClass ?? '',
                        ]"
                    >
                        <slot
                            v-if="getSummarySlot(col.id)"
                            :name="`summary-${col.id}`"
                            :summaries="getColumnSummaryItems(col.id)"
                            :column="columnRenderMeta.get(col.id)?.schema ?? resolveColumnSchema(col)"
                            :comparison="tableController.comparisonMeta.value"
                        />
                        <div
                            v-else-if="getColumnSummaryItems(col.id).length > 0"
                            class="space-y-0.5 tabular-nums"
                        >
                            <div
                                v-for="item in getColumnSummaryItems(col.id)"
                                :key="item.key"
                                :data-tabula-summary-item="item.key"
                                class="flex flex-col"
                            >
                                <span class="text-[10px] font-medium uppercase tracking-wide text-tabula-muted">
                                    {{ item.label }}
                                </span>
                                <span>{{ renderSummaryValue(item, col) }}</span>
                                <div
                                    v-if="showSummaryComparison && item.comparison"
                                    class="mt-0.5 inline-flex flex-wrap items-center gap-1.5"
                                >
                                    <TableVarianceBadge
                                        :comparison="item.comparison"
                                        :column="columnRenderMeta.get(col.id)?.schema ?? resolveColumnSchema(col)"
                                        :schema="tableController.schema.value"
                                        :meta="tableController.comparisonMeta.value"
                                        variant="footer"
                                        :ui="ui"
                                    />
                                    <TableComparisonSparkline
                                        v-if="resolveComparisonSparkline(item.comparison)"
                                        :sparkline="resolveComparisonSparkline(item.comparison)!"
                                        :sentiment="resolveComparisonSentiment(item.comparison)"
                                        :column="columnRenderMeta.get(col.id)?.schema ?? resolveColumnSchema(col)"
                                        :schema="tableController.schema.value"
                                    />
                                </div>
                            </div>
                        </div>
                    </td>
                    <td
                        v-if="rowActionsEnabled"
                        :style="utilityRenderMeta.rowActionsStyle"
                        :class="[densitySummaryPadding, utilityRenderMeta.rowActionsPinClasses.tfoot]"
                    />
                </tr>
            </tfoot>
        </table>

        <slot name="scroll-footer" />
    </div>
</template>

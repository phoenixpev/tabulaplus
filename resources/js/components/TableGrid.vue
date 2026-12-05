<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, watch } from 'vue'
import type { Cell, Column, Header, Row } from '@tanstack/vue-table'
import { formatSummaryItem, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    CellSlotProps,
    DataTableUiClasses,
    FilterSlotProps,
    HeaderSlotProps,
    ServerTableFeatures,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type {
    ActionSchema,
    ColumnAlignment,
    ColumnSchema,
    EmptyStateSchema,
    FilterSchema,
    SemanticTone,
} from '../types/schema'
import type { RowDetailPayload, TableGroupItem, TableRow, TableSummaryItem } from '../types/wire'
import TableExpandableRow from '@tabula/components/TableExpandableRow.vue'
import TableFilters from '@tabula/components/TableFilters.vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    isInteractiveRowClickTarget,
    makeCellInvoker,
    navigateToRowUrl,
} from './rowHelpers'

const {
    table: tableController,
    components,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
}>()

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

const sortAscIcon = computed(() => resolveIcon('sortAsc', plugin.icons))
const sortDescIcon = computed(() => resolveIcon('sortDesc', plugin.icons))
const sortNeutralIcon = computed(() => resolveIcon('sortNeutral', plugin.icons))
const moreVerticalIcon = computed(() => resolveIcon('moreVertical', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))

const openRowGroupKey = shallowRef<string | null>(null)
const collapsedGroupKeys = shallowRef<ReadonlySet<string>>(new Set())
const draggedRowKey = shallowRef<string | null>(null)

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

const rowActionsEnabled = computed(
    () => tableController.schema.value.row_actions.length > 0,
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

const visibleLeafColumns = computed(() => tableController.table.getVisibleLeafColumns())
const topPinnedRows = computed(() => tableController.table.getTopRows())
const centerRows = computed(() => tableController.table.getCenterRows())
const bottomPinnedRows = computed(() => tableController.table.getBottomRows())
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
    rows: readonly Row<ServerTableFeatures, TableRow<TCells>>[]
}

const isServerGrouped = computed(
    () =>
        tableController.groupBy.value !== null &&
        tableController.groups.value.length > 0,
)

function doesRowMatchGroup(
    row: Row<ServerTableFeatures, TableRow<TCells>>,
    group: TableGroupItem,
    groupByKey: string,
): boolean {
    if (Array.isArray(group.rows) && group.rows.some((entry) => entry._key === row.original._key)) {
        return true
    }
    const metaGroup = row.original.meta['_group_key'] ?? row.original.meta['_group']
    if (typeof metaGroup === 'string' && metaGroup === group.key) {
        return true
    }
    const rawVal = row.original.cells[groupByKey]
    if (rawVal === null || rawVal === undefined) {
        return group.key === '' || group.key === '__null__'
    }
    const strVal = String(rawVal)
    if (strVal === group.key) {
        return true
    }
    if (!/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/.test(group.key) || !strVal.startsWith(group.key)) {
        return false
    }
    const boundary = strVal.charAt(group.key.length)
    return boundary === '-' || boundary === 'T' || boundary === ' '
}

const renderedSections = computed<RenderedRowSection[]>(() => {
    const sections: RenderedRowSection[] = []

    if (topPinnedRows.value.length > 0) {
        sections.push({
            id: '_pinned_top',
            sectionType: 'top',
            rows: topPinnedRows.value,
        })
    }

    if (isServerGrouped.value && tableController.groupBy.value !== null) {
        const groupKeyCol = tableController.groupBy.value
        const assigned = new Set<string>()

        for (const group of tableController.groups.value) {
            const matched = centerRows.value.filter((row) => {
                if (assigned.has(row.original._key)) {
                    return false
                }
                if (doesRowMatchGroup(row, group, groupKeyCol)) {
                    assigned.add(row.original._key)
                    return true
                }
                return false
            })
            sections.push({
                id: `group:${group.key}`,
                sectionType: 'group',
                group,
                rows: collapsedGroupKeys.value.has(group.key) ? [] : matched,
            })
        }

        const leftover = centerRows.value.filter((row) => !assigned.has(row.original._key))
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

function toggleGroupCollapsed(groupKey: string): void {
    const next = new Set(collapsedGroupKeys.value)
    if (next.has(groupKey)) {
        next.delete(groupKey)
    } else {
        next.add(groupKey)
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

function isRowPinned(rowKey: string): boolean {
    return (
        tableController.rowPinning.value.top.includes(rowKey) ||
        tableController.rowPinning.value.bottom.includes(rowKey)
    )
}

function getRowPinnedPosition(rowKey: string): 'top' | 'bottom' | false {
    if (tableController.rowPinning.value.top.includes(rowKey)) {
        return 'top'
    }
    if (tableController.rowPinning.value.bottom.includes(rowKey)) {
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

function isRowFirst(rowKey: string): boolean {
    return tableController.rows.value[0]?._key === rowKey
}

function isRowLast(rowKey: string): boolean {
    const list = tableController.rows.value
    return list[list.length - 1]?._key === rowKey
}

function getVisibleLockBadge(row: TableRow<TCells>): string | null {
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

const densityCellPadding = computed(() => {
    switch (tableController.density.value) {
        case 'compact':
            return 'px-3 py-1.5'
        case 'spacious':
            return 'px-5 py-4'
        case 'comfortable':
        default:
            return 'px-4 py-3'
    }
})

const cellWrapClass = computed(() => {
    switch (tableController.wrapMode.value) {
        case 'wrap':
            return 'whitespace-normal break-words'
        case 'nowrap':
            return 'whitespace-nowrap'
        case 'truncate':
        default:
            return ''
    }
})

const CELL_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: '',
    info: 'bg-sky-50/70 text-sky-900 dark:bg-sky-950/30 dark:text-sky-200',
    success: 'bg-emerald-50/70 text-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200',
    warning: 'bg-amber-50/70 text-amber-900 dark:bg-amber-950/30 dark:text-amber-200',
    danger: 'bg-rose-50/70 text-rose-900 dark:bg-rose-950/30 dark:text-rose-200',
    muted: 'text-tabula-muted',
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

function isFilterSlotName(name: string): name is `filter-${string}` {
    return name.startsWith('filter-') && name !== 'filter-chips'
}

function getFilterSlotNames(): Array<`filter-${string}`> {
    return Object.keys(slots).filter(isFilterSlotName)
}

function alignmentClass(align: ColumnAlignment | undefined): string {
    if (align === 'center') {
        return 'text-center'
    }
    if (align === 'right') {
        return 'text-end'
    }
    return 'text-start'
}

function fallbackColumnSchema(id: string): ColumnSchema {
    return {
        key: id,
        label: id,
        description: null,
        unit: null,
        dynamic: false,
        align: 'left',
        sortable: false,
        nulls: null,
        searchable: false,
        toggleable: false,
        hidden_by_default: false,
        pinnable: false,
        default_pin: null,
        width: null,
        min_width: null,
        component: { name: 'tabula:text', props: {}, interactions: [] },
        meta: {},
    }
}

function resolveColumnSchema(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): ColumnSchema {
    return column.columnDef.meta?.schema ?? fallbackColumnSchema(column.id)
}

function getColumnWidthStyle(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): Record<string, string> | undefined {
    const sized = tableController.columnSizing.value[column.id]
    if (sized !== undefined) {
        return { width: `${sized}px`, minWidth: `${sized}px` }
    }
    const schema = column.columnDef.meta?.schema
    if (schema?.width) {
        return {
            width: schema.width,
            ...(schema.min_width ? { minWidth: schema.min_width } : {}),
        }
    }
    return undefined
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

function getPinnedClass(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
    isHeader: boolean,
): string {
    const pinned = column.getIsPinned()
    if (pinned === 'start') {
        return isHeader
            ? 'sticky start-0 z-20 bg-tabula-surface-subtle shadow-[1px_0_0_0_var(--color-tabula-border)]'
            : 'sticky start-0 z-10 bg-tabula-surface shadow-[1px_0_0_0_var(--color-tabula-border)]'
    }
    if (pinned === 'end') {
        return isHeader
            ? 'sticky end-0 z-20 bg-tabula-surface-subtle shadow-[-1px_0_0_0_var(--color-tabula-border)]'
            : 'sticky end-0 z-10 bg-tabula-surface shadow-[-1px_0_0_0_var(--color-tabula-border)]'
    }
    return ''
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

function buildCellProps(cell: Cell<ServerTableFeatures, TableRow<TCells>, unknown>) {
    return buildRowCellProps(
        tableController,
        cell.row.original,
        resolveColumnSchema(cell.column),
        cell.getValue(),
    )
}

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

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []

    for (const item of tableController.schema.value.row_actions) {
        if (item.type === 'group') {
            const children = item.actions.filter(
                (child) => allowed === undefined || allowed.includes(child.key),
            )
            if (children.length > 0) {
                visible.push({ ...item, actions: children })
            }
            continue
        }

        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }

    return visible
}

function resolveRowActionLabel(action: ActionSchema, row: TableRow<TCells>): string {
    return row._action_meta?.[action.key]?.label ?? action.label
}

function rowGroupMenuId(rowKey: string, groupKey: string): string {
    return `${rowKey}:${groupKey}`
}

function toggleRowActionGroup(rowKey: string, groupKey: string): void {
    const id = rowGroupMenuId(rowKey, groupKey)
    openRowGroupKey.value = openRowGroupKey.value === id ? null : id
}

async function triggerRowAction(action: ActionSchema, row: TableRow<TCells>): Promise<void> {
    openRowGroupKey.value = null
    await tableController.triggerAction(action, 'row', row)
}

function isRowDetailOpen(row: TableRow<TCells>): boolean {
    if (isSlideOverDetail.value) {
        return tableController.activeDrawerRowKey.value === row._key
    }
    return tableController.expandedRowKeys.value.includes(row._key)
}

async function onToggleRowDetail(row: TableRow<TCells>): Promise<void> {
    if (row._expandable === false) {
        return
    }
    if (isSlideOverDetail.value) {
        await tableController.openRowDrawer(row._key)
    } else {
        await tableController.toggleRowExpanded(row._key)
    }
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

function handleDocumentClick(event: MouseEvent): void {
    if (openRowGroupKey.value === null) {
        return
    }
    const target = event.target
    if (target instanceof Element && target.closest('[data-tabula-row-action-group]')) {
        return
    }
    openRowGroupKey.value = null
}

watch(
    () => openRowGroupKey.value,
    (next) => {
        if (typeof document === 'undefined') {
            return
        }
        if (next !== null) {
            document.addEventListener('click', handleDocumentClick)
        } else {
            document.removeEventListener('click', handleDocumentClick)
        }
    },
)

onScopeDispose(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', handleDocumentClick)
    }
})

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    if (isInteractiveRowClickTarget(event.target)) {
        return
    }
    tableController.setFocusedRow(row._key)
    emit('row-click', row, event)

    if (!event.defaultPrevented && row._url) {
        navigateToRowUrl(row, tableController.schema.value.transport)
    }
}
</script>

<template>
    <div class="overflow-x-auto" :class="ui?.tableWrapper">
        <p
            v-if="reorderEnabled"
            data-tabula-reorder-status
            class="sr-only"
            aria-live="polite"
        >
            {{ tableController.reorderAnnouncement.value }}
        </p>

        <table
            class="w-full border-collapse text-start text-sm text-tabula-text"
            :class="ui?.table"
        >
            <thead
                class="border-b border-tabula-border bg-tabula-surface-subtle text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                :class="ui?.thead"
            >
                <tr v-for="(headerGroup, groupIndex) in headerGroups" :key="headerGroup.id">
                    <th
                        v-if="reorderEnabled && groupIndex === 0"
                        scope="col"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        class="w-16 px-2 py-3 text-center align-middle"
                        :class="ui?.th"
                    >
                        <span class="sr-only">Reorder</span>
                    </th>

                    <th
                        v-if="rowPinningEnabled && groupIndex === 0"
                        scope="col"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        class="w-9 px-2 py-3 text-center align-middle"
                        :class="ui?.th"
                    >
                        <span class="sr-only">Pin</span>
                    </th>

                    <th
                        v-if="selectionEnabled && groupIndex === 0"
                        scope="col"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        class="w-10 px-3 py-3 text-center align-middle"
                        :class="ui?.th"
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
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        class="w-10 px-2 py-3 text-center align-middle"
                        :class="ui?.th"
                    >
                        <span class="sr-only">Details</span>
                    </th>

                    <th
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        scope="col"
                        :colspan="header.colSpan > 1 ? header.colSpan : undefined"
                        :aria-sort="getAriaSort(header.column)"
                        :data-tabula-column-group="header.column.columnDef.meta?.group?.key"
                        :style="getColumnWidthStyle(header.column)"
                        class="relative whitespace-nowrap px-4 py-3 font-semibold"
                        :class="[
                            alignmentClass(header.column.columnDef.meta?.align),
                            header.subHeaders.length === 0 ? getPinnedClass(header.column, true) : '',
                            header.column.columnDef.meta?.group ? 'border-b border-tabula-border' : '',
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
                            <slot
                                v-else-if="getHeaderSlot(header.column.id)"
                                :name="`header-${header.column.id}`"
                                :header="header"
                                :column="resolveColumnSchema(header.column)"
                                :table="tableController"
                            />
                            <button
                                v-else-if="header.column.getCanSort()"
                                type="button"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded px-1 -ms-1 text-tabula-text transition-colors hover:text-tabula-accent"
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
                                v-if="canResizeHeader(header)"
                                role="separator"
                                aria-orientation="vertical"
                                :aria-label="
                                    translate(tableController.schema.value, plugin.t, 'columns.resize', {
                                        column: resolveColumnSchema(header.column).label,
                                    })
                                "
                                :data-tabula-resize-handle="header.column.id"
                                class="absolute inset-y-0 end-0 w-1.5 cursor-col-resize select-none touch-none hover:bg-tabula-accent/40"
                                @mousedown.stop="header.getResizeHandler()($event)"
                                @touchstart.stop="header.getResizeHandler()($event)"
                                @dblclick.stop="tableController.autoFitColumn(header.column.id)"
                            />
                        </template>
                    </th>

                    <th
                        v-if="rowActionsEnabled && groupIndex === 0"
                        scope="col"
                        :rowspan="headerGroups.length > 1 ? headerGroups.length : undefined"
                        class="whitespace-nowrap px-4 py-3 text-end align-middle font-semibold"
                        :class="ui?.th"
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
                    class="border-t border-tabula-border bg-tabula-surface normal-case tracking-normal"
                >
                    <th v-if="reorderEnabled" class="px-2 py-2" />
                    <th v-if="rowPinningEnabled" class="px-2 py-2" />
                    <th v-if="selectionEnabled" class="px-3 py-2" />
                    <th v-if="expandingEnabled" class="px-2 py-2" />
                    <th
                        v-for="col in visibleLeafColumns"
                        :key="`hdr-filter-${col.id}`"
                        class="px-3 py-2 align-top font-normal"
                    >
                        <TableFilters
                            v-if="filterByColumnKey.get(col.id)"
                            compact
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
                            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </th>
                    <th v-if="rowActionsEnabled" class="px-3 py-2" />
                </tr>

                <tr
                    v-if="showHeaderFiltersRow && unmappedHeaderFilters.length > 0"
                    data-tabula-filter-header-extra
                    class="border-t border-tabula-border bg-tabula-surface normal-case tracking-normal"
                >
                    <th :colspan="visibleColumnCount" class="px-4 py-2 text-start font-normal">
                        <TableFilters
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
                            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </th>
                </tr>
            </thead>

            <tbody class="divide-y divide-tabula-border bg-tabula-surface" :class="ui?.tbody">
                <tr v-if="bodyRows.length === 0">
                    <td :colspan="visibleColumnCount" class="px-6 py-12 text-center" :class="ui?.empty">
                        <slot
                            v-if="slots.empty"
                            name="empty"
                            :has-active-filters="tableController.hasActiveFilters.value"
                            :empty-state="tableController.schema.value.empty_state"
                            :clear-filters="tableController.clearAllFilters"
                        />
                        <div v-else class="mx-auto max-w-md space-y-2">
                            <div
                                v-if="tableController.schema.value.empty_state.icon"
                                class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-tabula-surface-subtle text-tabula-muted"
                            >
                                <component
                                    :is="
                                        resolveIcon(
                                            tableController.schema.value.empty_state.icon,
                                            plugin.icons,
                                        )
                                    "
                                    class="h-5 w-5"
                                />
                            </div>
                            <p class="text-sm font-semibold text-tabula-text">
                                {{
                                    tableController.hasActiveFilters.value
                                        ? tableController.schema.value.empty_state.filtered_heading
                                        : tableController.schema.value.empty_state.heading
                                }}
                            </p>
                            <p class="text-xs text-tabula-muted">
                                {{
                                    tableController.hasActiveFilters.value
                                        ? tableController.schema.value.empty_state
                                              .filtered_description
                                        : tableController.schema.value.empty_state.description
                                }}
                            </p>
                            <div v-if="tableController.hasActiveFilters.value" class="pt-2">
                                <button
                                    type="button"
                                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle"
                                    @click="tableController.clearAllFilters()"
                                >
                                    {{
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            'empty.clear_filters',
                                        )
                                    }}
                                </button>
                            </div>
                            <div
                                v-else-if="tableController.schema.value.empty_state.action !== null"
                                class="pt-2"
                            >
                                <button
                                    type="button"
                                    :data-tabula-action="
                                        tableController.schema.value.empty_state.action.key
                                    "
                                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                                    @click="
                                        tableController.triggerAction(
                                            tableController.schema.value.empty_state.action,
                                            'table',
                                        )
                                    "
                                >
                                    {{ tableController.schema.value.empty_state.action.label }}
                                </button>
                            </div>
                        </div>
                    </td>
                </tr>

                <template v-for="section in renderedSections" v-else :key="section.id">
                    <tr
                        v-if="section.group"
                        :data-tabula-group-header="section.group.key"
                        class="border-b border-tabula-border bg-tabula-surface-subtle/80 text-xs font-semibold text-tabula-text"
                    >
                        <th v-if="reorderEnabled" class="px-2 py-2" />
                        <th v-if="rowPinningEnabled" class="px-2 py-2" />
                        <th v-if="selectionEnabled" class="px-3 py-2" />
                        <th v-if="expandingEnabled" class="px-2 py-2" />
                        <td
                            v-for="(col, colIdx) in visibleLeafColumns"
                            :key="`grp-${section.group.key}-${col.id}`"
                            class="px-4 py-2 align-middle"
                            :class="[alignmentClass(col.columnDef.meta?.align), getPinnedClass(col, false)]"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <button
                                    v-if="colIdx === 0"
                                    type="button"
                                    :data-tabula-group-toggle="section.group.key"
                                    :aria-expanded="!collapsedGroupKeys.has(section.group.key)"
                                    class="inline-flex items-center gap-2 text-start font-semibold text-tabula-text hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="toggleGroupCollapsed(section.group.key)"
                                >
                                    <component
                                        :is="
                                            collapsedGroupKeys.has(section.group.key)
                                                ? chevronRightIcon
                                                : chevronDownIcon
                                        "
                                        class="h-3.5 w-3.5 shrink-0 rtl:rotate-180"
                                    />
                                    <span>{{ section.group.label }}</span>
                                    <span
                                        data-tabula-group-count
                                        class="inline-flex items-center rounded-full bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-muted ring-1 ring-tabula-border"
                                    >
                                        {{ section.group.count }}
                                    </span>
                                </button>

                                <div
                                    v-if="getGroupColumnSubtotals(section.group, col.id).length > 0"
                                    :data-tabula-group-subtotal="col.id"
                                    class="ms-auto flex flex-wrap gap-2 font-mono text-[11px] tabular-nums text-tabula-muted"
                                >
                                    <span
                                        v-for="item in getGroupColumnSubtotals(section.group, col.id)"
                                        :key="item.key"
                                    >
                                        {{ item.label ? `${item.label}: ` : '' }}{{ renderSummaryValue(item, col) }}
                                    </span>
                                </div>
                            </div>
                        </td>
                        <th v-if="rowActionsEnabled" class="px-4 py-2" />
                    </tr>

                    <template v-for="row in section.rows" :key="row.id">
                        <tr
                            :data-tabula-row="row.original._key"
                            :data-tabula-row-pinned="
                                section.sectionType === 'top' || section.sectionType === 'bottom'
                                    ? section.sectionType
                                    : undefined
                            "
                            :data-tabula-row-locked="
                                tableController.isRowLockedByOther(row.original) ? 'true' : undefined
                            "
                            :data-tabula-highlighted="
                                tableController.highlightedRowKey.value === row.original._key
                                    ? 'true'
                                    : undefined
                            "
                            :data-tabula-focused="
                                tableController.focusedRowKey.value === row.original._key
                                    ? 'true'
                                    : undefined
                            "
                            :data-tabula-row-flash="getRowFlashType(row.original._key)"
                            :draggable="reorderEnabled && tableController.canReorder.value"
                            class="transition-colors hover:bg-tabula-surface-subtle/60"
                            :class="[
                                getRowToneClass(row.original),
                                row.original._url ? 'cursor-pointer' : '',
                                section.sectionType === 'top'
                                    ? 'sticky top-0 z-10 bg-tabula-surface shadow-[0_1px_0_0_var(--color-tabula-border)]'
                                    : section.sectionType === 'bottom'
                                      ? 'sticky bottom-0 z-10 bg-tabula-surface shadow-[0_-1px_0_0_var(--color-tabula-border)]'
                                      : '',
                                tableController.highlightedRowKey.value === row.original._key
                                    ? 'bg-tabula-accent/10 ring-2 ring-inset ring-tabula-accent animate-pulse motion-reduce:animate-none'
                                    : '',
                                tableController.focusedRowKey.value === row.original._key
                                    ? 'bg-tabula-accent/5 ring-1 ring-inset ring-tabula-accent/40'
                                    : '',
                                getRowFlashType(row.original._key) === 'added'
                                    ? 'bg-emerald-50/70 dark:bg-emerald-950/25'
                                    : getRowFlashType(row.original._key) === 'updated'
                                      ? 'bg-amber-50/60 dark:bg-amber-950/25'
                                      : '',
                                ui?.tr,
                            ]"
                            @click="onRowClick(row.original, $event)"
                            @contextmenu="onRowContextMenu(row.original, $event)"
                            @dragstart="reorderEnabled && onDragStartRow(row.original._key, $event)"
                            @dragover="reorderEnabled && tableController.canReorder.value && $event.preventDefault()"
                            @drop="reorderEnabled && onDropOnRow(row.original._key)"
                        >
                            <td
                                v-if="reorderEnabled"
                                data-tabula-reorder-cell
                                aria-roledescription="sortable"
                                class="w-16 px-2 text-center align-middle"
                                :class="densityCellPadding"
                                @click.stop
                            >
                                <div class="inline-flex items-center gap-0.5">
                                    <span
                                        :data-tabula-drag-handle="row.original._key"
                                        :title="tableController.reorderDisabledReason.value ?? undefined"
                                        class="inline-flex min-h-7 min-w-6 items-center justify-center rounded text-tabula-muted"
                                        :class="
                                            tableController.canReorder.value
                                                ? 'cursor-grab hover:text-tabula-text active:cursor-grabbing'
                                                : 'cursor-not-allowed opacity-40'
                                        "
                                    >
                                        <component :is="gripIcon" class="h-3.5 w-3.5" />
                                    </span>
                                    <button
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-move-up="row.original._key"
                                        :disabled="!tableController.canReorder.value || isRowFirst(row.original._key)"
                                        :title="tableController.reorderDisabledReason.value ?? undefined"
                                        :aria-label="translate(tableController.schema.value, plugin.t, 'accessibility.move_up', { key: row.original._key })"
                                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                        @click.stop="tableController.moveRow(row.original._key, 'up')"
                                    >
                                        <component :is="arrowUpIcon" class="h-3 w-3" />
                                    </button>
                                    <button
                                        type="button"
                                        data-tabula-stop-row-click
                                        :data-tabula-move-down="row.original._key"
                                        :disabled="!tableController.canReorder.value || isRowLast(row.original._key)"
                                        :title="tableController.reorderDisabledReason.value ?? undefined"
                                        :aria-label="translate(tableController.schema.value, plugin.t, 'accessibility.move_down', { key: row.original._key })"
                                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                        @click.stop="tableController.moveRow(row.original._key, 'down')"
                                    >
                                        <component :is="arrowDownIcon" class="h-3 w-3" />
                                    </button>
                                </div>
                            </td>

                            <td
                                v-if="rowPinningEnabled"
                                data-tabula-pin-cell
                                class="w-9 px-2 text-center align-middle"
                                :class="densityCellPadding"
                                @click.stop
                            >
                                <button
                                    type="button"
                                    data-tabula-stop-row-click
                                    :data-tabula-pin-btn="row.original._key"
                                    :aria-pressed="isRowPinned(row.original._key)"
                                    :aria-label="
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            isRowPinned(row.original._key) ? 'pin.unpin' : 'pin.top',
                                        )
                                    "
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded transition-colors"
                                    :class="
                                        isRowPinned(row.original._key)
                                            ? 'bg-tabula-accent/15 text-tabula-accent'
                                            : 'text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text'
                                    "
                                    @click.stop="onTogglePinRow(row.original._key)"
                                >
                                    <component :is="pinIcon" class="h-3.5 w-3.5" />
                                </button>
                            </td>

                            <td
                                v-if="selectionEnabled"
                                data-tabula-select-cell
                                class="w-10 px-3 text-center align-middle"
                                :class="densityCellPadding"
                            >
                                <input
                                    type="checkbox"
                                    :checked="tableController.isRowSelected(row.original)"
                                    :disabled="!tableController.isRowSelectable(row.original)"
                                    :title="tableController.getRowDisabledReason(row.original) ?? undefined"
                                    :aria-label="
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            'accessibility.select_row',
                                            { key: row.original._key },
                                        )
                                    "
                                    data-tabula-stop-row-click
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                    @click.stop
                                    @change="tableController.toggleRowSelection(row.original)"
                                />
                            </td>

                            <td
                                v-if="expandingEnabled"
                                data-tabula-expand-cell
                                class="w-10 px-2 text-center align-middle"
                                :class="densityCellPadding"
                            >
                                <button
                                    v-if="row.original._expandable !== false"
                                    type="button"
                                    data-tabula-stop-row-click
                                    :data-tabula-expand-btn="row.original._key"
                                    :aria-expanded="isRowDetailOpen(row.original)"
                                    :aria-label="
                                        isRowDetailOpen(row.original)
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
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click.stop="onToggleRowDetail(row.original)"
                                    @mouseenter="onHoverRowDetail(row.original)"
                                >
                                    <component
                                        :is="isRowDetailOpen(row.original) ? chevronDownIcon : chevronRightIcon"
                                        class="h-4 w-4 rtl:rotate-180"
                                    />
                                </button>
                            </td>

                            <td
                                v-for="(cell, cellIndex) in row.getVisibleCells()"
                                :key="cell.id"
                                :data-tabula-cell="cell.column.id"
                                :title="row.original._cell_meta?.[cell.column.id]?.tooltip ?? undefined"
                                :style="getColumnWidthStyle(cell.column)"
                                class="align-middle"
                                :class="[
                                    densityCellPadding,
                                    cellWrapClass,
                                    alignmentClass(cell.column.columnDef.meta?.align),
                                    getPinnedClass(cell.column, false),
                                    getCellToneClass(row.original, cell.column.id),
                                    ui?.td,
                                ]"
                            >
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <div
                                        class="min-w-0 flex-1"
                                        :class="
                                            tableController.isRowLockedByOther(row.original)
                                                ? 'pointer-events-none opacity-65'
                                                : ''
                                        "
                                    >
                                        <slot
                                            v-if="getCellSlot(cell.column.id)"
                                            :name="`cell-${cell.column.id}`"
                                            :row="row.original"
                                            :value="cell.getValue()"
                                            :cell="cell"
                                            :column="resolveColumnSchema(cell.column)"
                                            :invoke="makeCellInvoker(tableController, row.original._key, cell.column.id)"
                                        />
                                        <component
                                            :is="tableController.resolveCellComponent(resolveColumnSchema(cell.column))"
                                            v-else
                                            v-bind="buildCellProps(cell)"
                                        />
                                    </div>

                                    <span
                                        v-if="cellIndex === 0 && getVisibleLockBadge(row.original) !== null"
                                        :data-tabula-row-lock="row.original._key"
                                        class="inline-flex shrink-0 items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-200"
                                    >
                                        <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                                        <span>{{ getVisibleLockBadge(row.original) }}</span>
                                    </span>
                                </div>
                            </td>

                            <td
                                v-if="rowActionsEnabled"
                                data-tabula-row-actions
                                class="whitespace-nowrap text-end align-middle"
                                :class="[densityCellPadding, ui?.td]"
                            >
                                <slot
                                    v-if="slots['row-actions']"
                                    name="row-actions"
                                    :row="row.original"
                                    :actions="getVisibleRowActions(row.original)"
                                    :trigger="triggerRowAction"
                                />
                                <div v-else class="inline-flex items-center justify-end gap-1.5">
                                    <template
                                        v-for="action in getVisibleRowActions(row.original)"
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
                                                :data-tabula-action="action.key"
                                                :disabled="tableController.isRowLockedByOther(row.original)"
                                                aria-haspopup="menu"
                                                :aria-expanded="
                                                    openRowGroupKey ===
                                                    rowGroupMenuId(row.original._key, action.key)
                                                "
                                                :aria-label="action.label"
                                                class="inline-flex min-h-7 min-w-7 items-center justify-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                                @click.stop="
                                                    toggleRowActionGroup(row.original._key, action.key)
                                                "
                                                @keydown.escape="openRowGroupKey = null"
                                            >
                                                <component :is="moreVerticalIcon" class="h-3.5 w-3.5" />
                                                <span class="sr-only">{{ action.label }}</span>
                                            </button>

                                            <div
                                                v-if="
                                                    openRowGroupKey ===
                                                    rowGroupMenuId(row.original._key, action.key)
                                                "
                                                role="menu"
                                                class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 text-start shadow-lg"
                                            >
                                                <button
                                                    v-for="child in action.actions"
                                                    :key="child.key"
                                                    type="button"
                                                    role="menuitem"
                                                    data-tabula-stop-row-click
                                                    :data-tabula-action="child.key"
                                                    class="flex w-full items-center gap-2 px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                    :class="
                                                        child.variant === 'danger'
                                                            ? 'text-tabula-danger'
                                                            : ''
                                                    "
                                                    @click.stop="triggerRowAction(child, row.original)"
                                                >
                                                    <span>{{
                                                        resolveRowActionLabel(child, row.original)
                                                    }}</span>
                                                </button>
                                            </div>
                                        </div>

                                        <button
                                            v-else
                                            type="button"
                                            data-tabula-stop-row-click
                                            :data-tabula-action="action.key"
                                            :disabled="tableController.isRowLockedByOther(row.original)"
                                            class="inline-flex min-h-7 min-w-7 items-center gap-1 rounded border px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-45"
                                            :class="ACTION_VARIANT_CLASSES[action.variant]"
                                            @click.stop="triggerRowAction(action, row.original)"
                                        >
                                            <span>{{ resolveRowActionLabel(action, row.original) }}</span>
                                        </button>
                                    </template>
                                </div>
                            </td>
                        </tr>

                        <tr
                            v-if="
                                expandingEnabled &&
                                !isSlideOverDetail &&
                                tableController.expandedRowKeys.value.includes(row.original._key)
                            "
                            :data-tabula-expanded-row="row.original._key"
                            class="bg-tabula-surface-subtle/50"
                        >
                            <td :colspan="visibleColumnCount" class="p-4 sm:p-5">
                                <TableExpandableRow
                                    :table="tableController"
                                    :row="row.original"
                                    :components="components"
                                    :ui="ui"
                                >
                                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                                        <slot name="row-detail" v-bind="slotProps" />
                                    </template>
                                </TableExpandableRow>
                            </td>
                        </tr>
                    </template>
                </template>
            </tbody>

            <tfoot
                v-if="hasSummaries"
                data-tabula-tfoot
                class="border-t-2 border-tabula-border bg-tabula-surface-subtle/80 text-xs font-semibold text-tabula-text"
            >
                <tr>
                    <td v-if="reorderEnabled" class="px-2 py-2.5" />
                    <td v-if="rowPinningEnabled" class="px-2 py-2.5" />
                    <td v-if="selectionEnabled" class="px-3 py-2.5" />
                    <td v-if="expandingEnabled" class="px-2 py-2.5" />
                    <td
                        v-for="col in visibleLeafColumns"
                        :key="`summary-${col.id}`"
                        :data-tabula-summary-cell="col.id"
                        class="px-4 py-2.5 align-top"
                        :class="[alignmentClass(col.columnDef.meta?.align), getPinnedClass(col, false)]"
                    >
                        <slot
                            v-if="getSummarySlot(col.id)"
                            :name="`summary-${col.id}`"
                            :summaries="getColumnSummaryItems(col.id)"
                            :column="resolveColumnSchema(col)"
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
                            </div>
                        </div>
                    </td>
                    <td v-if="rowActionsEnabled" class="px-4 py-2.5" />
                </tr>
            </tfoot>
        </table>
    </div>
</template>

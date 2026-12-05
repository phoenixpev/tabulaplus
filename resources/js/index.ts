import { defineAsyncComponent } from 'vue'
export * from './headless'
export type * from './types/index'
export {
    builtInCellComponents,
    resolveRegisteredCellComponent,
} from './registry/componentRegistry'
export {
    builtInViewModes,
    resolveRegisteredViewModeComponent,
} from './registry/viewModeRegistry'
export { default as ActionButtonCell } from './cells/ActionButtonCell.vue'
export { default as AvatarCell } from './cells/AvatarCell.vue'
export { default as BadgeCell } from './cells/BadgeCell.vue'
export { default as BooleanCell } from './cells/BooleanCell.vue'
export { default as CheckboxCell } from './cells/CheckboxCell.vue'
export { default as CodeCell } from './cells/CodeCell.vue'
export { default as DateCell } from './cells/DateCell.vue'
export { default as EditableDateCell } from './cells/EditableDateCell.vue'
export { default as EditableMoneyCell } from './cells/EditableMoneyCell.vue'
export { default as EditableNumberCell } from './cells/EditableNumberCell.vue'
export { default as EditableTextCell } from './cells/EditableTextCell.vue'
export { default as LinkCell } from './cells/LinkCell.vue'
export { default as MaskedTextCell } from './cells/MaskedTextCell.vue'
export { default as MoneyCell } from './cells/MoneyCell.vue'
export { default as NumberCell } from './cells/NumberCell.vue'
export { default as ProgressCell } from './cells/ProgressCell.vue'
export { default as SelectCell } from './cells/SelectCell.vue'
export { default as StackCell } from './cells/StackCell.vue'
export { default as StatusDotCell } from './cells/StatusDotCell.vue'
export { default as TagListCell } from './cells/TagListCell.vue'
export { default as TextCell } from './cells/TextCell.vue'
export { default as ToggleCell } from './cells/ToggleCell.vue'
export { default as TruncatedTextCell } from './cells/TruncatedTextCell.vue'
export { default as DataTable } from '@tabula/components/DataTable.vue'
export { default as DataTableContent } from '@tabula/components/DataTableContent.vue'
export { default as TableActionModal } from '@tabula/components/TableActionModal.vue'
export { default as TableBulkBar } from '@tabula/components/TableBulkBar.vue'
export { default as TableColumnCustomizer } from '@tabula/components/TableColumnCustomizer.vue'
export { default as TableDebugFooter } from '@tabula/components/TableDebugFooter.vue'
export { default as TableErrorBanner } from '@tabula/components/TableErrorBanner.vue'
export { default as TableExpandableRow } from '@tabula/components/TableExpandableRow.vue'
export { default as TableExportModal } from '@tabula/components/TableExportModal.vue'
export { default as TableFilterChips } from '@tabula/components/TableFilterChips.vue'
export { default as TableFilters } from '@tabula/components/TableFilters.vue'
export { default as TableGrid } from '@tabula/components/TableGrid.vue'
export { default as TableImportModal } from '@tabula/components/TableImportModal.vue'
export { default as TableManagedModal } from '@tabula/components/TableManagedModal.vue'
export { default as TableMobileCards } from '@tabula/components/TableMobileCards.vue'
export { default as TablePagination } from '@tabula/components/TablePagination.vue'
export { default as TableQuickCreateRow } from '@tabula/components/TableQuickCreateRow.vue'
export { default as TableSkeleton } from '@tabula/components/TableSkeleton.vue'
export { default as TableSlideOverDrawer } from '@tabula/components/TableSlideOverDrawer.vue'
export { default as TableTabsBar } from '@tabula/components/TableTabsBar.vue'
export { default as TableToolbar } from '@tabula/components/TableToolbar.vue'
export { default as TableUndoToast } from '@tabula/components/TableUndoToast.vue'
export { default as TableViewsBar } from '@tabula/components/TableViewsBar.vue'

export const TableListView = defineAsyncComponent(() => import('./views/TableListView.vue'))
export const TableSplitInboxView = defineAsyncComponent(
    () => import('./views/TableSplitInboxView.vue'),
)
export const TableGridView = defineAsyncComponent(() => import('./views/TableGridView.vue'))
export const TableKanbanView = defineAsyncComponent(() => import('./views/TableKanbanView.vue'))
export const TableCalendarView = defineAsyncComponent(() => import('./views/TableCalendarView.vue'))
export const TableTimelineView = defineAsyncComponent(() => import('./views/TableTimelineView.vue'))
export const TableMapView = defineAsyncComponent(() => import('./views/TableMapView.vue'))

export const TableChartStrip = defineAsyncComponent(
    () => import('@tabula/components/TableChartStrip.vue'),
)
export const TableQueryBuilder = defineAsyncComponent(
    () => import('@tabula/components/TableQueryBuilder.vue'),
)
export const TableBatchEditBar = defineAsyncComponent(
    () => import('@tabula/components/TableBatchEditBar.vue'),
)
export const TableCommandPalette = defineAsyncComponent(
    () => import('@tabula/components/TableCommandPalette.vue'),
)
export const TableGlobalSearch = defineAsyncComponent(
    () => import('@tabula/components/TableGlobalSearch.vue'),
)
export const TableRealtimeBanner = defineAsyncComponent(
    () => import('@tabula/components/TableRealtimeBanner.vue'),
)
export const TableRowContextMenu = defineAsyncComponent(
    () => import('@tabula/components/TableRowContextMenu.vue'),
)
export const TableCompareRowsModal = defineAsyncComponent(
    () => import('@tabula/components/TableCompareRowsModal.vue'),
)

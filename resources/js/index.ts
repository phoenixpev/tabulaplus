import { defineAsyncComponent, type MaybeRefOrGetter } from 'vue'
import { useServerTable as useHeadlessServerTable } from './composables/useServerTable'
import { builtInCellComponents } from './registry/componentRegistry'
import { builtInViewModes } from './registry/viewModeRegistry'
import type { UseServerTableOptions, UseServerTableReturn } from './types/components'
import type { TableInitialPayload } from './types/wire'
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
export function useServerTable<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    initial: MaybeRefOrGetter<TableInitialPayload<TCells>>,
    options: UseServerTableOptions<TCells> = {},
): UseServerTableReturn<TCells> {
    return useHeadlessServerTable<TCells>(initial, {
        builtInCellComponents,
        builtInViewModes,
        ...options,
    })
}
export { default as ActionButtonCell } from './cells/ActionButtonCell.vue'
export const ApprovalStatusCell = defineAsyncComponent(
    () => import('./cells/ApprovalStatusCell.vue'),
)
export const AttachmentCell = defineAsyncComponent(() => import('./cells/AttachmentCell.vue'))
export { default as AvatarCell } from './cells/AvatarCell.vue'
export { default as BadgeCell } from './cells/BadgeCell.vue'
export { default as BooleanCell } from './cells/BooleanCell.vue'
export { default as CheckboxCell } from './cells/CheckboxCell.vue'
export { default as CodeCell } from './cells/CodeCell.vue'
export { default as DateCell } from './cells/DateCell.vue'
export const EditableDateCell = defineAsyncComponent(
    () => import('./cells/EditableDateCell.vue'),
)
export const EditableMoneyCell = defineAsyncComponent(
    () => import('./cells/EditableMoneyCell.vue'),
)
export const EditableNumberCell = defineAsyncComponent(
    () => import('./cells/EditableNumberCell.vue'),
)
export const EditableTextCell = defineAsyncComponent(
    () => import('./cells/EditableTextCell.vue'),
)
export { default as LinkCell } from './cells/LinkCell.vue'
export const MaskedTextCell = defineAsyncComponent(
    () => import('./cells/MaskedTextCell.vue'),
)
export { default as MoneyCell } from './cells/MoneyCell.vue'
export { default as NumberCell } from './cells/NumberCell.vue'
export { default as ProgressCell } from './cells/ProgressCell.vue'
export const SelectCell = defineAsyncComponent(() => import('./cells/SelectCell.vue'))
export { default as StackCell } from './cells/StackCell.vue'
export { default as StatusDotCell } from './cells/StatusDotCell.vue'
export { default as TagListCell } from './cells/TagListCell.vue'
export { default as TextCell } from './cells/TextCell.vue'
export { default as ToggleCell } from './cells/ToggleCell.vue'
export const TruncatedTextCell = defineAsyncComponent(
    () => import('./cells/TruncatedTextCell.vue'),
)
export { default as DataTable } from '@tabula/components/DataTable.vue'
export { default as DataTableContent } from '@tabula/components/DataTableContent.vue'
export const TableActionModal = defineAsyncComponent(
    () => import('@tabula/components/TableActionModal.vue'),
)
export const TableBreakGlassRevealModal = defineAsyncComponent(
    () => import('@tabula/components/TableBreakGlassRevealModal.vue'),
)
export const TableActionDryRunPreview = defineAsyncComponent(
    () => import('@tabula/components/TableActionDryRunPreview.vue'),
)
export { default as TableBulkBar } from '@tabula/components/TableBulkBar.vue'
export const TableColumnCustomizer = defineAsyncComponent(
    () => import('@tabula/components/TableColumnCustomizer.vue'),
)
export const TableComparisonControl = defineAsyncComponent(
    () => import('@tabula/components/TableComparisonControl.vue'),
)
export const TableComparisonSparkline = defineAsyncComponent(
    () => import('@tabula/components/TableComparisonSparkline.vue'),
)
export const TableVarianceBadge = defineAsyncComponent(
    () => import('@tabula/components/TableVarianceBadge.vue'),
)
export { default as TableDebugFooter } from '@tabula/components/TableDebugFooter.vue'
export { default as TableErrorBanner } from '@tabula/components/TableErrorBanner.vue'
export const TableExpandableRow = defineAsyncComponent(
    () => import('@tabula/components/TableExpandableRow.vue'),
)
export const TableExportModal = defineAsyncComponent(
    () => import('@tabula/components/TableExportModal.vue'),
)
export { default as TableFilterChips } from '@tabula/components/TableFilterChips.vue'
export const TableFilters = defineAsyncComponent(
    () => import('@tabula/components/TableFilters.vue'),
)
export { default as TableGrid } from '@tabula/components/TableGrid.vue'
export const TableImportModal = defineAsyncComponent(
    () => import('@tabula/components/TableImportModal.vue'),
)
export const TableImportTransformEditor = defineAsyncComponent(
    () => import('@tabula/components/TableImportTransformEditor.vue'),
)
export const TableManagedModal = defineAsyncComponent(
    () => import('@tabula/components/TableManagedModal.vue'),
)
export const TableMobileCards = defineAsyncComponent(
    () => import('@tabula/components/TableMobileCards.vue'),
)
export { default as TablePagination } from '@tabula/components/TablePagination.vue'
export const TableQuickCreateRow = defineAsyncComponent(
    () => import('@tabula/components/TableQuickCreateRow.vue'),
)
export { default as TableSkeleton } from '@tabula/components/TableSkeleton.vue'
export const TableSlideOverDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableSlideOverDrawer.vue'),
)
export const TableCommentsDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableCommentsDrawer.vue'),
)
export const TableCellCommentPopover = defineAsyncComponent(
    () => import('@tabula/components/TableCellCommentPopover.vue'),
)
export const TableDocumentPreviewDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableDocumentPreviewDrawer.vue'),
)
export { default as TableTabsBar } from '@tabula/components/TableTabsBar.vue'
export { default as TableToolbar } from '@tabula/components/TableToolbar.vue'
export { default as TableUndoToast } from '@tabula/components/TableUndoToast.vue'
export const TableViewsBar = defineAsyncComponent(
    () => import('@tabula/components/TableViewsBar.vue'),
)

export const TableListView = defineAsyncComponent(() => import('./views/TableListView.vue'))
export const TableSplitInboxView = defineAsyncComponent(
    () => import('./views/TableSplitInboxView.vue'),
)
export const TableGridView = defineAsyncComponent(() => import('./views/TableGridView.vue'))
export const TableKanbanView = defineAsyncComponent(() => import('./views/TableKanbanView.vue'))
export const TableCalendarView = defineAsyncComponent(() => import('./views/TableCalendarView.vue'))
export const TableTimelineView = defineAsyncComponent(() => import('./views/TableTimelineView.vue'))
export const TableGanttView = defineAsyncComponent(() => import('./views/TableGanttView.vue'))
export const TableMapView = defineAsyncComponent(() => import('./views/TableMapView.vue'))
export const TableTreeGridView = defineAsyncComponent(() => import('./views/TableTreeGridView.vue'))
export const TablePivotView = defineAsyncComponent(() => import('./views/TablePivotView.vue'))
export const TableCurrencyControl = defineAsyncComponent(
    () => import('@tabula/components/TableCurrencyControl.vue'),
)
export const TableGroupByControl = defineAsyncComponent(
    () => import('@tabula/components/TableGroupByControl.vue'),
)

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
export const TableRecordMergeModal = defineAsyncComponent(
    () => import('@tabula/components/TableRecordMergeModal.vue'),
)
export const TableScheduleModal = defineAsyncComponent(
    () => import('@tabula/components/TableScheduleModal.vue'),
)
export const TableAlertsModal = defineAsyncComponent(
    () => import('@tabula/components/TableAlertsModal.vue'),
)
export const TableFormattingRulesModal = defineAsyncComponent(
    () => import('@tabula/components/TableFormattingRulesModal.vue'),
)
export const TableFormulaBuilderModal = defineAsyncComponent(
    () => import('@tabula/components/TableFormulaBuilderModal.vue'),
)
export const TableApprovalTrail = defineAsyncComponent(
    () => import('@tabula/components/TableApprovalTrail.vue'),
)
export const TableBulkPartialFailureNotice = defineAsyncComponent(
    () => import('@tabula/components/TableBulkPartialFailureNotice.vue'),
)
export const TableAiAssistantBar = defineAsyncComponent(
    () => import('@tabula/components/TableAiAssistantBar.vue'),
)
export const TableAiComparePreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiComparePreview.vue'),
)
export const TableAiActionConfirmModal = defineAsyncComponent(
    () => import('@tabula/components/TableAiActionConfirmModal.vue'),
)
export const TableAiBatchEditReview = defineAsyncComponent(
    () => import('@tabula/components/TableAiBatchEditReview.vue'),
)
export const TableAiRowDrillDownPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowDrillDownPreview.vue'),
)
export const TableAiDiagnosticsPanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiDiagnosticsPanel.vue'),
)
export const TableAiChartPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiChartPreview.vue'),
)
export const TableChartRenderer = defineAsyncComponent(
    () => import('@tabula/components/TableChartRenderer.vue'),
)
export const TableAiPromptLibraryPopover = defineAsyncComponent(
    () => import('@tabula/components/TableAiPromptLibraryPopover.vue'),
)
export const TableAiPromptParamForm = defineAsyncComponent(
    () => import('@tabula/components/TableAiPromptParamForm.vue'),
)
export const TableAiSummaryDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableAiSummaryDrawer.vue'),
)
export const TableAiApprovalTriagePanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiApprovalTriagePanel.vue'),
)
export const TableAiImportSuggestions = defineAsyncComponent(
    () => import('@tabula/components/TableAiImportSuggestions.vue'),
)
export const TableAiRowPinPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowPinPreview.vue'),
)
export const TableAiFormattingPrompt = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormattingPrompt.vue'),
)
export const TableAiFormattingPreviewBanner = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormattingPreviewBanner.vue'),
)
export const TableAiFormulaPrompt = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormulaPrompt.vue'),
)
export const TableAiFormulaModal = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormulaModal.vue'),
)
export const TableAiSavedViewPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiSavedViewPreview.vue'),
)
export const TableAiQuickCreatePopover = defineAsyncComponent(
    () => import('@tabula/components/TableAiQuickCreatePopover.vue'),
)
export const TableAiOutlierCards = defineAsyncComponent(
    () => import('@tabula/components/TableAiOutlierCards.vue'),
)
export const TableAiWhatIfDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableAiWhatIfDrawer.vue'),
)
export const TableAiImpactSummary = defineAsyncComponent(
    () => import('@tabula/components/TableAiImpactSummary.vue'),
)
export const TableAiCompoundCard = defineAsyncComponent(
    () => import('@tabula/components/TableAiCompoundCard.vue'),
)
export const TableChangeHistoryDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableChangeHistoryDrawer.vue'),
)
export const TableChangeHistoryPanel = defineAsyncComponent(
    () => import('@tabula/components/TableChangeHistoryPanel.vue'),
)
export const TableFrozenSnapshotBanner = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotBanner.vue'),
)
export const TableFrozenSnapshotsModal = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotsModal.vue'),
)
export const TableFrozenSnapshotDiffModal = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotDiffModal.vue'),
)
export const TablePortalShell = defineAsyncComponent(
    () => import('@tabula/components/TablePortalShell.vue'),
)
export const TableFindReplaceBar = defineAsyncComponent(
    () => import('@tabula/components/TableFindReplaceBar.vue'),
)
export const TableHygieneDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableHygieneDrawer.vue'),
)
export const TableDuplicateClustersPanel = defineAsyncComponent(
    () => import('@tabula/components/TableDuplicateClustersPanel.vue'),
)

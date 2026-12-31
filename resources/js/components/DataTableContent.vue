<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onMounted,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
    type Component,
} from 'vue'
import { provideTabulaCellEnv } from '../cells/cellEnv'
import { useGridFindReplace } from '../composables/useGridFindReplace'
import { useServerTable } from '../composables/useServerTable'
import type { SpreadsheetMutationEntry } from '../composables/useSpreadsheetEditing'
import {
    MINIMAL_THEME_UI,
    isMinimalTheme,
    mergeDataTableUiClasses,
    translate,
} from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { builtInCellComponents } from '../registry/componentRegistry'
import { resolveComponentFromRegistries, unwrapComponentEntry } from '../registry/unwrapComponent'
import { builtInViewModes } from '../registry/viewModeRegistry'
import { getServerTableRuntimeBridge } from '../transports/types'
import { flattenActions } from '../utils/actionFields'
import { escapeSelectorAttr, resolveEffectiveDir } from '../utils/dom'
import { normalizeMaxHeight, resolveMobileBreakpointMaxPx } from '../utils/layout'
import { sanitizeViewOptions } from '../utils/queryState'
import { getFilterSlotNames, getPrefixedSlotNames } from '../utils/slots'
import {
    createEmptySkippedCounts,
    gridCellCoordKey,
    isCellEditableForRow,
} from '../utils/spreadsheet'
import type {
    AiAssistantMode,
    DataTableEmits,
    DataTableSlots,
    DataTableUiClasses,
    GridFindReplaceMode,
    NormalizedGridCellRange,
    PivotDrillThroughPayload,
    SpreadsheetBatchSummary,
    UseGridRangeSelectionReturn,
    UseServerTableOptions,
    UseSpreadsheetEditingReturn,
} from '../types/components'
import type { DuplicateClusterItem, HygieneIssueItem } from '../types/hygiene'
import type { ColumnSchema, FormulaColumnMetaSchema, TransportMode } from '../types/schema'
import type { FilterValue, ViewOptionValue } from '../types/state'
import type { TableTransport } from '../types/transport'
import type {
    AiFormulaProposalResponse,
    TableInitialPayload,
    TableRow,
} from '../types/wire'
import TableBulkBar from '@tabula/components/TableBulkBar.vue'
import TableDebugFooter from '@tabula/components/TableDebugFooter.vue'
import TableErrorBanner from '@tabula/components/TableErrorBanner.vue'
import TableFilterChips from '@tabula/components/TableFilterChips.vue'
import TableGrid from '@tabula/components/TableGrid.vue'
import TablePagination from '@tabula/components/TablePagination.vue'
import TableTabsBar from '@tabula/components/TableTabsBar.vue'
import TableToolbar from '@tabula/components/TableToolbar.vue'
import TableUndoToast from '@tabula/components/TableUndoToast.vue'

const TableActionModal = defineAsyncComponent(() => import('@tabula/components/TableActionModal.vue'))
const TableBreakGlassRevealModal = defineAsyncComponent(
    () => import('@tabula/components/TableBreakGlassRevealModal.vue'),
)
const TableBatchEditBar = defineAsyncComponent(() => import('@tabula/components/TableBatchEditBar.vue'))
const TableFilters = defineAsyncComponent(() => import('@tabula/components/TableFilters.vue'))
const TableManagedModal = defineAsyncComponent(() => import('@tabula/components/TableManagedModal.vue'))
const TableMobileCards = defineAsyncComponent(() => import('@tabula/components/TableMobileCards.vue'))
const TableQuickCreateRow = defineAsyncComponent(() => import('@tabula/components/TableQuickCreateRow.vue'))
const TableViewsBar = defineAsyncComponent(() => import('@tabula/components/TableViewsBar.vue'))
const TableExportModal = defineAsyncComponent(() => import('@tabula/components/TableExportModal.vue'))
const TableImportModal = defineAsyncComponent(() => import('@tabula/components/TableImportModal.vue'))
const TableSlideOverDrawer = defineAsyncComponent(() => import('@tabula/components/TableSlideOverDrawer.vue'))
const TableChangeHistoryDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableChangeHistoryDrawer.vue'),
)
const TableDocumentPreviewDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableDocumentPreviewDrawer.vue'),
)
const TableChartStrip = defineAsyncComponent(() => import('@tabula/components/TableChartStrip.vue'))
const TableCommandPalette = defineAsyncComponent(() => import('@tabula/components/TableCommandPalette.vue'))
const TableRealtimeBanner = defineAsyncComponent(() => import('@tabula/components/TableRealtimeBanner.vue'))
const TableRowContextMenu = defineAsyncComponent(() => import('@tabula/components/TableRowContextMenu.vue'))
const TableCompareRowsModal = defineAsyncComponent(() => import('@tabula/components/TableCompareRowsModal.vue'))
const TableRecordMergeModal = defineAsyncComponent(
    () => import('@tabula/components/TableRecordMergeModal.vue'),
)
const TableScheduleModal = defineAsyncComponent(() => import('@tabula/components/TableScheduleModal.vue'))
const TableAlertsModal = defineAsyncComponent(() => import('@tabula/components/TableAlertsModal.vue'))
const TableFormattingRulesModal = defineAsyncComponent(
    () => import('@tabula/components/TableFormattingRulesModal.vue'),
)
const TableFormulaBuilderModal = defineAsyncComponent(
    () => import('@tabula/components/TableFormulaBuilderModal.vue'),
)
const TableBulkPartialFailureNotice = defineAsyncComponent(
    () => import('@tabula/components/TableBulkPartialFailureNotice.vue'),
)
const TableAiAssistantBar = defineAsyncComponent(() => import('@tabula/components/TableAiAssistantBar.vue'))
const TableAiActionConfirmModal = defineAsyncComponent(
    () => import('@tabula/components/TableAiActionConfirmModal.vue'),
)
const TableAiDiagnosticsPanel = defineAsyncComponent(() => import('@tabula/components/TableAiDiagnosticsPanel.vue'))
const TableAiSummaryDrawer = defineAsyncComponent(() => import('@tabula/components/TableAiSummaryDrawer.vue'))
const TableAiFormattingPreviewBanner = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormattingPreviewBanner.vue'),
)
const TableAiFormulaModal = defineAsyncComponent(() => import('@tabula/components/TableAiFormulaModal.vue'))
const TableAiSavedViewPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiSavedViewPreview.vue'),
)
const TableAiCompoundCard = defineAsyncComponent(
    () => import('@tabula/components/TableAiCompoundCard.vue'),
)
const TableAiWhatIfDrawer = defineAsyncComponent(() => import('@tabula/components/TableAiWhatIfDrawer.vue'))
const TableFrozenSnapshotBanner = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotBanner.vue'),
)
const TableFrozenSnapshotsModal = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotsModal.vue'),
)
const TableFrozenSnapshotDiffModal = defineAsyncComponent(
    () => import('@tabula/components/TableFrozenSnapshotDiffModal.vue'),
)
const TableCommentsDrawer = defineAsyncComponent(() => import('@tabula/components/TableCommentsDrawer.vue'))
const TableCellCommentPopover = defineAsyncComponent(
    () => import('@tabula/components/TableCellCommentPopover.vue'),
)
const TableFindReplaceBar = defineAsyncComponent(
    () => import('@tabula/components/TableFindReplaceBar.vue'),
)
const TableHygieneDrawer = defineAsyncComponent(
    () => import('@tabula/components/TableHygieneDrawer.vue'),
)

const props = withDefaults(
    defineProps<{
        initial: TableInitialPayload<TCells>
        options?: UseServerTableOptions<TCells> | undefined
        transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
        components?: UseServerTableOptions<TCells>['components'] | undefined
        views?: UseServerTableOptions<TCells>['views'] | undefined
        ui?: DataTableUiClasses | undefined
        variant?: 'default' | 'embedded' | undefined
        topScrollbar?: boolean | undefined
        maxHeight?: string | number | null | undefined
    }>(),
    {
        topScrollbar: undefined,
    },
)

const emit = defineEmits<DataTableEmits<TCells>>()
const slots = defineSlots<DataTableSlots<TCells>>()

const plugin = useTabulaContext()

const resolvedOptions: UseServerTableOptions<TCells> = {
    builtInCellComponents,
    builtInViewModes,
    ...(props.options ?? {}),
    ...(props.transport !== undefined ? { transport: props.transport } : {}),
    ...(props.components !== undefined ? { components: props.components } : {}),
    ...(props.views !== undefined ? { views: props.views } : {}),
    onFrontendAction: async (event) => {
        await props.options?.onFrontendAction?.(event)
        emit('action', event)
    },
}

const tableState = useServerTable<TCells>(() => props.initial, resolvedOptions)
const runtimeBridge = getServerTableRuntimeBridge<TCells>(tableState)
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

provideTabulaCellEnv({
    searchTerm: computed(() => tableState.queryState.value.search),
    highlightSearch: computed(() => tableState.schema.value.capabilities.highlight_search),
    locale: computed(() => tableState.schema.value.locale),
    timezone: computed(() => tableState.schema.value.timezone),
    precognitionEnabled: computed(
        () => props.options?.precognition ?? tableState.schema.value.capabilities.precognition,
    ),
    formatters: plugin.formatters,
    icons: plugin.icons,
    ui: computed(() => effectiveUi.value),
    schema: tableState.schema,
    validateCellInteraction: tableState.validateCellInteraction,
    isBatchEditMode: tableState.isBatchEditMode,
    dirtyCells: tableState.dirtyCells,
    stageCellChange: tableState.stageCellChange,
    revertCellChange: tableState.revertCellChange,
    breakGlass: tableState.breakGlass,
    openAttachmentDrawer: tableState.openAttachmentDrawer,
    uploadAttachments: tableState.uploadAttachments,
    uploadingAttachmentKeys: tableState.uploadingAttachmentKeys,
    attachmentErrors: tableState.attachmentErrors,
    isRowLockedByOther: (row) => tableState.isRowLockedByOther(row as TableRow<TCells>),
})

const rootRef = useTemplateRef<HTMLElement>('rootEl')
const toolbarRef = useTemplateRef<{ focusSearch: () => void }>('toolbarEl')
const tableGridRef = useTemplateRef<{
    scrollContainerEl: HTMLDivElement | null
    rangeSelection?: UseGridRangeSelectionReturn | undefined
    spreadsheetEditing?: UseSpreadsheetEditingReturn | undefined
    visibleRenderedRows?: readonly TableRow<TCells>[] | undefined
}>('tableGridEl')
const quickCreateRowRef = useTemplateRef<{ focusRecommendedTarget: () => void }>('quickCreateRowEl')
const infiniteSentinelRef = useTemplateRef<HTMLDivElement>('infiniteSentinelEl')
const isExportModalOpen = shallowRef(false)
const isImportModalOpen = shallowRef(false)
const isScheduleModalOpen = shallowRef(false)
const isAlertsModalOpen = shallowRef(false)
const isFormattingModalOpen = shallowRef(false)
const hasOpenedFormattingModal = shallowRef(false)
const formattingInitialColumn = shallowRef<string | null>(null)
const formattingShowAiPrompt = shallowRef(false)
const isFormulaModalOpen = shallowRef(false)
const hasOpenedFormulaModal = shallowRef(false)
const editingFormula = shallowRef<FormulaColumnMetaSchema | null>(null)
const isAiBarOpen = shallowRef(false)
const hasOpenedAiBar = shallowRef(false)
const aiBarMode = shallowRef<AiAssistantMode>('query')
const aiBarInitialMode = shallowRef<AiAssistantMode>('query')
const isAiSummaryOpen = shallowRef(false)
const hasOpenedAiSummary = shallowRef(false)
const aiSummaryMode = shallowRef<'summary' | 'approval_triage'>('summary')
const isAiFormattingPromptOpen = shallowRef(false)
const isAiFormulaModalOpen = shallowRef(false)
const hasOpenedAiFormulaModal = shallowRef(false)
const activeFormulaProposal = shallowRef<AiFormulaProposalResponse | null>(null)
const isAiSavedViewOpen = shallowRef(false)
const hasOpenedAiSavedView = shallowRef(false)
const hasOpenedAiCompound = shallowRef(false)
const isAiWhatIfOpen = shallowRef(false)
const hasOpenedAiWhatIf = shallowRef(false)
const isFrozenSnapshotsModalOpen = shallowRef(false)
const hasOpenedFrozenSnapshotsModal = shallowRef(false)
const frozenInitialSignOffId = shallowRef<string | null>(null)
const isFrozenDiffModalOpen = shallowRef(false)
const hasOpenedFrozenDiffModal = shallowRef(false)
const hasOpenedDrawer = shallowRef(tableState.activeDrawerRowKey.value !== null)
const hasOpenedChangeHistoryDrawer = shallowRef(tableState.changeHistory.activeRowKey.value !== null)
const hasOpenedAttachmentDrawer = shallowRef(tableState.attachmentDrawer.value !== null)
const hasOpenedActionModal = shallowRef(
    tableState.pendingInteractionConfirm.value !== null ||
        tableState.pendingActionDialog.value !== null,
)
const hasOpenedBreakGlassModal = shallowRef(
    tableState.breakGlass.pendingRequest.value !== null,
)
const hasOpenedAiActionConfirm = shallowRef(tableState.ai.actionProposal.value !== null)
const hasOpenedManagedModal = shallowRef(tableState.managedModal.value !== null)
const hasOpenedExport = shallowRef(false)
const hasOpenedImport = shallowRef(false)
const hasOpenedScheduleModal = shallowRef(false)
const hasOpenedAlertsModal = shallowRef(false)
const scheduleModalPrefill = shallowRef<{
    savedViewId?: string | null | undefined
    format?: string | undefined
    columns?: string[] | undefined
} | null>(null)
const alertsModalPrefill = shallowRef<{
    savedViewId?: string | null | undefined
} | null>(null)
const hasOpenedCommandPalette = shallowRef(false)
const hasOpenedCompareModal = shallowRef(false)
const hasOpenedCommentsDrawer = shallowRef(false)
const hasOpenedCommentsPopover = shallowRef(false)
const hasOpenedMergeModal = shallowRef(tableState.merge?.isOpen.value === true)
const hasOpenedHygieneDrawer = shallowRef(tableState.hygiene.isDrawerOpen.value)
const hasOpenedFindReplaceBar = shallowRef(false)
const hasOpenedContextMenu = shallowRef(false)
const contextMenuState = shallowRef<{
    row: TableRow<TCells>
    x: number
    y: number
    columnKey: string | null
    anchorEl: HTMLElement | null
} | null>(null)
const isSidebarOpen = shallowRef(tableState.schema.value.filter_layout === 'sidebar')
const isMobileViewport = shallowRef(false)

watch(
    () => tableState.activeDrawerRowKey.value,
    (nextKey) => {
        if (nextKey !== null) {
            hasOpenedDrawer.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.changeHistory.activeRowKey.value,
    (nextKey) => {
        if (nextKey !== null) {
            hasOpenedChangeHistoryDrawer.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.attachmentDrawer.value !== null,
    (nextOpen) => {
        if (nextOpen) {
            hasOpenedAttachmentDrawer.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () =>
        tableState.pendingInteractionConfirm.value !== null ||
        tableState.pendingActionDialog.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedActionModal.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.breakGlass.pendingRequest.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedBreakGlassModal.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.ai.actionProposal.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedAiActionConfirm.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () =>
        tableState.schema.value.capabilities.ai_compound_proposals === true &&
        (tableState.ai.compoundProposal.value !== null ||
            tableState.ai.compoundStatus.value === 'loading' ||
            tableState.ai.compoundStatus.value === 'error'),
    (isOpen) => {
        if (isOpen) {
            hasOpenedAiCompound.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.ai.savedViewStatus.value,
    (nextStatus, prevStatus) => {
        if (prevStatus === 'proposal' && nextStatus === 'idle') {
            isAiSavedViewOpen.value = false
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.managedModal.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedManagedModal.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.isCommandPaletteOpen.value,
    (nextOpen) => {
        if (nextOpen) {
            hasOpenedCommandPalette.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.compareModalRows.value,
    (nextRows) => {
        if (nextRows !== null && nextRows.length >= 2) {
            hasOpenedCompareModal.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () =>
        tableState.comments.isEnabled.value &&
        tableState.comments.activeDrawerRowKey.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedCommentsDrawer.value = true
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () =>
        tableState.comments.isEnabled.value &&
        tableState.comments.activePopover.value !== null,
    (isOpen) => {
        if (isOpen) {
            hasOpenedCommentsPopover.value = true
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => tableState.merge?.isOpen.value === true,
    (nextOpen) => {
        if (nextOpen) {
            hasOpenedMergeModal.value = true
        }
    },
    { flush: 'sync' },
)

watch(
    () => tableState.hygiene.isDrawerOpen.value,
    (nextOpen) => {
        if (nextOpen) {
            hasOpenedHygieneDrawer.value = true
        }
    },
    { flush: 'sync' },
)

function refreshHygieneState(): void {
    if (!tableState.hygiene.isEnabled.value) {
        return
    }
    void tableState.hygiene.refresh()
}

let pendingMergeCommitSuccess = false
watch(
    () => [
        tableState.merge?.isCommitting.value === true,
        tableState.merge?.isOpen.value === true,
    ] as const,
    ([committing, open], [prevCommitting, prevOpen]) => {
        if (committing) {
            pendingMergeCommitSuccess = true
            return
        }
        if (prevCommitting && !committing) {
            const hadError =
                tableState.merge?.commitError.value !== null ||
                tableState.merge?.conflictState.value !== null ||
                tableState.merge?.previewError.value !== null
            if (hadError) {
                pendingMergeCommitSuccess = false
                return
            }
            if (!open) {
                pendingMergeCommitSuccess = false
                refreshHygieneState()
            }
            return
        }
        if (pendingMergeCommitSuccess && prevOpen && !open) {
            pendingMergeCommitSuccess = false
            refreshHygieneState()
            return
        }
        if (!open) {
            pendingMergeCommitSuccess = false
        }
    },
    { flush: 'sync' },
)

const orderedVisibleColumns = computed<readonly ColumnSchema[]>(() => {
    const schemaCols = tableState.schema.value.columns
    const vis = tableState.columnVisibility.value
    const byKey = new Map(schemaCols.map((col) => [col.key, col]))
    const ordered: ColumnSchema[] = []
    const seen = new Set<string>()
    for (const key of tableState.columnOrder.value) {
        const col = byKey.get(key)
        if (col && vis[col.key] !== false) {
            ordered.push(col)
            seen.add(col.key)
        }
    }
    for (const col of schemaCols) {
        if (!seen.has(col.key) && vis[col.key] !== false) {
            ordered.push(col)
        }
    }
    return ordered
})

const lockedByOtherKeys = computed<ReadonlySet<string>>(() => {
    const locked = new Set<string>()
    for (const row of tableState.rows.value) {
        if (tableState.isRowLockedByOther(row)) {
            locked.add(row._key)
        }
    }
    return locked
})

function stageFindReplaceMutations(
    entries: readonly SpreadsheetMutationEntry[],
    label = 'replace',
): SpreadsheetBatchSummary {
    const gridEditing = tableGridRef.value?.spreadsheetEditing
    if (gridEditing) {
        return gridEditing.stageSpreadsheetMutations(entries, label)
    }
    const schema = tableState.schema.value
    const skippedByReason = createEmptySkippedCounts()
    const rowMap = new Map(tableState.rows.value.map((row) => [row._key, row]))
    const colMap = new Map(schema.columns.map((col) => [col.key, col]))
    const lockedKeys = lockedByOtherKeys.value

    const deduped = new Map<string, SpreadsheetMutationEntry>()
    for (const entry of entries) {
        deduped.set(gridCellCoordKey(entry.rowKey, entry.colKey), entry)
    }

    const valid: Array<{
        rowKey: string
        colKey: string
        value: unknown
        interaction: 'update' | 'toggle'
        payload: Record<string, unknown>
        version: string | null
    }> = []
    const projectedKeys = new Set(tableState.dirtyCells.value.keys())

    for (const [cellKey, entry] of deduped.entries()) {
        const row = rowMap.get(entry.rowKey)
        const col = colMap.get(entry.colKey)
        if (!row || !col) {
            skippedByReason.out_of_bounds++
            continue
        }
        const editability = isCellEditableForRow(row, col, lockedKeys)
        if (!editability.editable) {
            skippedByReason[editability.reason]++
            continue
        }
        const existingDirty = tableState.dirtyCells.value.get(cellKey)
        const originalValue =
            existingDirty !== undefined && existingDirty.originalValue !== undefined
                ? existingDirty.originalValue
                : (row.cells[col.key] ?? null)

        if (Object.is(entry.value, originalValue)) {
            projectedKeys.delete(cellKey)
        } else {
            projectedKeys.add(cellKey)
        }

        valid.push({
            rowKey: entry.rowKey,
            colKey: entry.colKey,
            value: entry.value,
            interaction:
                entry.interaction === 'toggle' || entry.interaction === 'update'
                    ? entry.interaction
                    : editability.interaction,
            payload: entry.payload ?? { value: entry.value },
            version: existingDirty?.version ?? row._version ?? null,
        })
    }

    const skippedCount =
        skippedByReason.locked +
        skippedByReason.masked +
        skippedByReason.unauthorized +
        skippedByReason.non_editable +
        skippedByReason.invalid_coercion +
        skippedByReason.out_of_bounds
    const configuredMax = schema.batch_editing?.max_changes_per_batch
    const maxChanges =
        typeof configuredMax === 'number' && Number.isFinite(configuredMax) && configuredMax > 0
            ? Math.trunc(configuredMax)
            : 200

    if (projectedKeys.size > maxChanges) {
        runtimeBridge?.pushActionToast(
            translate(schema, plugin.t, 'spreadsheet.batch_limit_exceeded', {
                requested: projectedKeys.size,
                max: maxChanges,
            }),
            'error',
        )
        return { stagedCount: 0, skippedCount, skippedByReason }
    }

    if (valid.length === 0) {
        if (skippedCount > 0) {
            runtimeBridge?.pushActionToast(
                translate(schema, plugin.t, 'spreadsheet.staged_with_skipped', {
                    staged: 0,
                    skipped: skippedCount,
                }),
                'warning',
            )
        }
        return { stagedCount: 0, skippedCount, skippedByReason }
    }

    tableState.toggleBatchEditMode(true)
    for (const item of valid) {
        tableState.stageCellChange(item.rowKey, item.colKey, item.value, {
            interaction: item.interaction,
            payload: item.payload,
            version: item.version,
            source: 'user',
        })
    }

    const summary: SpreadsheetBatchSummary = {
        stagedCount: valid.length,
        skippedCount,
        skippedByReason,
    }
    const toastMsg =
        skippedCount > 0
            ? translate(schema, plugin.t, 'spreadsheet.staged_with_skipped', {
                  staged: valid.length,
                  skipped: skippedCount,
              })
            : translate(schema, plugin.t, 'spreadsheet.staged_summary', {
                  staged: valid.length,
              })
    runtimeBridge?.pushActionToast(`${toastMsg} (${label})`, 'success')
    return summary
}

const useMobileCards = computed(() => {
    const mode = tableState.schema.value.mobile_layout?.mode ?? 'scroll'
    if (mode === 'cards') {
        return true
    }
    if (mode === 'auto') {
        return isMobileViewport.value
    }
    return false
})

const hasCustomTableViewOverride = computed<boolean>(() => {
    const mode =
        tableState.viewMode.value === 'table'
            ? tableState.activeViewMode.value
            : tableState.schema.value.view_modes.find((m) => m.key === 'table') ?? null
    const compName = mode?.component ?? 'tabula:view-table'
    return Boolean(
        props.views?.[compName] ??
            props.options?.views?.[compName] ??
            plugin.views[compName],
    )
})

const activeFindRange = computed<NormalizedGridCellRange | null>(
    () => tableGridRef.value?.rangeSelection?.activeRange.value ?? null,
)
const hasFindSelection = computed<boolean>(() => activeFindRange.value !== null)
const findReplaceRows = computed<readonly TableRow<TCells>[]>(
    () => tableGridRef.value?.visibleRenderedRows ?? tableState.rows.value,
)

const findReplace = useGridFindReplace({
    schema: tableState.schema,
    rows: findReplaceRows,
    columns: orderedVisibleColumns,
    dirtyCells: tableState.dirtyCells,
    activeRange: activeFindRange,
    lockedByOtherKeys,
    stageSpreadsheetMutations: stageFindReplaceMutations,
    enabled: () =>
        !useMobileCards.value &&
        !hasCustomTableViewOverride.value &&
        tableState.frozenSnapshots?.isArchiveMode.value !== true,
    formatters: plugin.formatters,
    pluginTranslator: plugin.t,
    onNotify: (message, tone) => {
        runtimeBridge?.pushActionToast(message, tone)
    },
    registerKeydownDelegate: runtimeBridge?.registerKeydownDelegate,
    isOverlayActive: () =>
        tableState.isCommandPaletteOpen.value ||
        tableState.pendingActionDialog.value !== null ||
        tableState.ai.actionProposal.value !== null ||
        tableState.managedModal.value !== null ||
        tableState.merge?.isOpen.value === true ||
        tableState.pendingInteractionConfirm.value !== null ||
        tableState.breakGlass.pendingRequest.value !== null ||
        tableState.activeDrawerRowKey.value !== null ||
        tableState.changeHistory.activeRowKey.value !== null ||
        tableState.attachmentDrawer.value !== null ||
        tableState.hygiene.isDrawerOpen.value,
})

watch(
    () => findReplace.isOpen.value,
    (nextOpen, prevOpen) => {
        if (nextOpen) {
            if (
                hasCustomTableViewOverride.value ||
                tableState.frozenSnapshots?.isArchiveMode.value === true
            ) {
                findReplace.close()
                return
            }
            if (tableState.viewMode.value !== 'table') {
                tableState.setViewMode('table')
            }
            hasOpenedFindReplaceBar.value = true
            return
        }
        if (prevOpen) {
            const barEl = rootRef.value?.querySelector('[data-tabula-find-replace-bar]') ?? null
            const activeEl = typeof document !== 'undefined' ? document.activeElement : null
            if (barEl && activeEl && barEl.contains(activeEl)) {
                void nextTick(() => {
                    const scroller = tableGridRef.value?.scrollContainerEl
                    if (scroller?.hasAttribute('tabindex')) {
                        scroller.focus()
                    } else {
                        rootRef.value?.focus()
                    }
                })
            }
        }
    },
    { flush: 'sync' },
)

watch(
    () =>
        tableState.schema.value.capabilities.find_replace === true &&
        tableState.frozenSnapshots?.isArchiveMode.value !== true,
    (allowed) => {
        if (!allowed) {
            findReplace.close()
        }
    },
)

function openFindBar(mode: GridFindReplaceMode = 'find'): void {
    if (
        tableState.schema.value.capabilities.find_replace !== true ||
        tableState.frozenSnapshots?.isArchiveMode.value === true ||
        hasCustomTableViewOverride.value
    ) {
        return
    }
    if (tableState.viewMode.value !== 'table') {
        tableState.setViewMode('table')
    }
    findReplace.open(mode)
}

function resolveKnownRow(
    rowKey: string,
    fallbackVersion: string | null = null,
    fallbackCells: Record<string, unknown> = {},
): TableRow<TCells> {
    return (
        tableState.rows.value.find((item) => item._key === rowKey) ??
        tableState.selectedRowCache.value[rowKey] ??
        tableState.pinnedRowCache.value[rowKey] ??
        tableState.drillDownRowCache.value[rowKey] ?? {
            _key: rowKey,
            _version: fallbackVersion,
            cells: { ...fallbackCells } as TCells,
            meta: {},
        }
    )
}

async function onHygieneReviewMerge(payload: {
    cluster: DuplicateClusterItem
    rowKeys: string[]
    mergeActionKey: string | null
}): Promise<void> {
    if (typeof tableState.openMergeModal !== 'function') {
        return
    }
    const schema = tableState.schema.value
    const candidateKey = payload.mergeActionKey ?? schema.hygiene?.merge_action_key ?? null
    const allBulkActions = flattenActions(schema.bulk_actions)
    const allHeaderActions = flattenActions(schema.header_actions)
    const allRowActions = flattenActions(schema.row_actions)

    const mergeAction =
        (candidateKey !== null
            ? allBulkActions.find((action) => action.type === 'modal' && action.key === candidateKey) ??
              allHeaderActions.find((action) => action.type === 'modal' && action.key === candidateKey) ??
              allRowActions.find((action) => action.type === 'modal' && action.key === candidateKey)
            : undefined) ??
        allBulkActions.find(
            (action) =>
                action.type === 'modal' &&
                action.merge_config !== null &&
                action.merge_config !== undefined,
        )

    if (!mergeAction) {
        runtimeBridge?.pushActionToast('No merge action is configured for duplicates.', 'warning')
        return
    }

    const memberByKey = new Map(payload.cluster.members.map((member) => [member._key, member]))
    const targetRows: TableRow<TCells>[] = []
    const seenKeys = new Set<string>()
    for (const rowKey of payload.rowKeys) {
        if (seenKeys.has(rowKey)) {
            continue
        }
        seenKeys.add(rowKey)
        const member = memberByKey.get(rowKey)
        targetRows.push(
            resolveKnownRow(rowKey, member?._version ?? null, member?.preview ?? {}),
        )
    }

    if (targetRows.length < 2) {
        return
    }

    tableState.hygiene.closeDrawer()
    await tableState.openMergeModal(mergeAction, targetRows)
}

async function onHygieneFixInline(payload: {
    rowKey: string
    column: string
    issue: HygieneIssueItem
}): Promise<void> {
    tableState.hygiene.closeDrawer()
    tableState.setFocusedRow(payload.rowKey)
    if (tableState.viewMode.value !== 'table') {
        tableState.setViewMode('table')
    }
    await nextTick()
    const rowIdx = tableState.rows.value.findIndex((row) => row._key === payload.rowKey)
    if (rowIdx >= 0) {
        tableState.scrollToRow(rowIdx)
        await nextTick()
    }
    const scopeEl = tableGridRef.value?.scrollContainerEl ?? rootRef.value
    if (!scopeEl) {
        return
    }
    const rowAttr = escapeSelectorAttr(payload.rowKey)
    const colAttr = escapeSelectorAttr(payload.column)
    const cellEl = scopeEl.querySelector<HTMLElement>(
        `[data-tabula-row="${rowAttr}"] [data-tabula-cell="${colAttr}"]`,
    )
    if (!cellEl) {
        if (rowIdx < 0) {
            runtimeBridge?.pushActionToast(
                'Row is not on the current page. Apply the hygiene issues preset to locate it.',
                'info',
            )
        }
        return
    }
    if (typeof cellEl.scrollIntoView === 'function') {
        cellEl.scrollIntoView({ block: 'nearest', inline: 'nearest' })
    }
    const interactiveEl = cellEl.querySelector<HTMLElement>(
        'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )
    if (interactiveEl) {
        interactiveEl.focus()
    } else {
        if (!cellEl.hasAttribute('tabindex')) {
            cellEl.setAttribute('tabindex', '-1')
        }
        cellEl.focus()
    }
}

async function onHygieneFixAction(payload: {
    rowKey: string
    actionKey: string
    issue: HygieneIssueItem
}): Promise<void> {
    const schema = tableState.schema.value
    const rowAction = flattenActions(schema.row_actions).find(
        (action) => action.key === payload.actionKey,
    )
    const headerAction = rowAction
        ? undefined
        : flattenActions(schema.header_actions).find(
              (action) => action.key === payload.actionKey,
          )
    const bulkAction =
        rowAction || headerAction
            ? undefined
            : flattenActions(schema.bulk_actions).find(
                  (action) => action.key === payload.actionKey,
              )

    const targetAction = rowAction ?? headerAction ?? bulkAction
    if (!targetAction) {
        runtimeBridge?.pushActionToast(
            `Fix action "${payload.actionKey}" is not available.`,
            'warning',
        )
        return
    }

    const row = resolveKnownRow(payload.rowKey, payload.issue.row_version)
    tableState.hygiene.closeDrawer()
    if (rowAction) {
        await tableState.triggerRowAction(rowAction, row)
    } else if (headerAction) {
        await tableState.triggerAction(headerAction, 'table', row)
    } else {
        await tableState.triggerAction(targetAction, 'row', row)
    }
}

function onRowContextMenu(row: TableRow<TCells>, event?: MouseEvent): void {
    if (!event || typeof row !== 'object' || row === null || !('_key' in row)) {
        return
    }
    const cellEl =
        event.target instanceof Element
            ? event.target.closest<HTMLElement>('[data-tabula-cell]')
            : null
    hasOpenedContextMenu.value = true
    contextMenuState.value = {
        row,
        x: event.clientX,
        y: event.clientY,
        columnKey: cellEl?.getAttribute('data-tabula-cell') ?? null,
        anchorEl: cellEl,
    }
}

const canOpenAiQueryOrPrefill = computed<boolean>(() =>
    Boolean(
        tableState.ai.canQuery.value ||
            tableState.ai.canRowDrillDown.value ||
            tableState.ai.canPinRows.value ||
            tableState.ai.canCompareRows.value ||
            tableState.ai.canExportPrefill.value ||
            tableState.ai.canSchedulePrefill.value ||
            tableState.ai.canAlertPrefill.value,
    ),
)

const canOpenAiBar = computed<boolean>(() =>
    Boolean(
        tableState.ai.canOpenAssistant.value ||
            tableState.ai.canFormatRules.value ||
            tableState.ai.canProposeAction.value ||
            tableState.ai.canBatchEdit.value ||
            tableState.ai.canAuthorFormula.value ||
            tableState.ai.canQuickCreatePrefill.value ||
            tableState.ai.canDiagnose.value ||
            tableState.ai.canPromptLibrary.value,
    ),
)

function resolveOptionalBridgeModal(key: string): Component | null {
    const entry =
        props.components?.[key] ??
        props.options?.components?.[key] ??
        plugin.components[key]
    return entry ? unwrapComponentEntry(entry) : null
}

const scheduleModalComponent = computed(() =>
    tableState.schema.value.capabilities.scheduled_reports
        ? (resolveOptionalBridgeModal('tabula:schedule-modal') ?? TableScheduleModal)
        : null,
)

const alertsModalComponent = computed(() =>
    tableState.schema.value.capabilities.table_alerts
        ? (resolveOptionalBridgeModal('tabula:alerts-modal') ?? TableAlertsModal)
        : null,
)

const effectiveScheduleModalPrefill = computed(
    () => tableState.ai.pendingSchedulePrefill.value ?? scheduleModalPrefill.value,
)

const effectiveAlertsModalPrefill = computed(
    () => tableState.ai.pendingAlertPrefill.value ?? alertsModalPrefill.value,
)

function clearSchedulePrefill(): void {
    scheduleModalPrefill.value = null
    tableState.ai.clearPendingPrefill('schedule')
}

function clearAlertsPrefill(): void {
    alertsModalPrefill.value = null
    tableState.ai.clearPendingPrefill('alert')
}

function openExportModal(): void {
    hasOpenedExport.value = true
    isExportModalOpen.value = true
}

function closeExportModal(): void {
    isExportModalOpen.value = false
    tableState.ai.clearPendingPrefill('export')
}

function closeScheduleModal(): void {
    isScheduleModalOpen.value = false
    clearSchedulePrefill()
}

function closeAlertsModal(): void {
    isAlertsModalOpen.value = false
    clearAlertsPrefill()
}

function openFrozenSnapshotsModal(signOffSnapshotId?: string | null): void {
    if (tableState.schema.value.capabilities.frozen_snapshots !== true) {
        return
    }
    frozenInitialSignOffId.value = signOffSnapshotId ?? null
    hasOpenedFrozenSnapshotsModal.value = true
    isFrozenSnapshotsModalOpen.value = true
}

function closeFrozenSnapshotsModal(): void {
    isFrozenSnapshotsModalOpen.value = false
    frozenInitialSignOffId.value = null
}

function openFrozenDiffModal(): void {
    if (tableState.schema.value.capabilities.frozen_snapshots !== true) {
        return
    }
    hasOpenedFrozenDiffModal.value = true
    isFrozenDiffModalOpen.value = true
}

function closeFrozenDiffModal(): void {
    isFrozenDiffModalOpen.value = false
}

watch(
    () => tableState.frozenSnapshots?.isArchiveMode.value ?? false,
    (active) => {
        if (!active) {
            isFrozenDiffModalOpen.value = false
        }
    },
)

function onOpenAiPrefill(kind: 'export' | 'schedule' | 'alert'): void {
    if (kind === 'export') {
        openExportModal()
        return
    }
    if (kind === 'schedule' && tableState.schema.value.capabilities.scheduled_reports) {
        scheduleModalPrefill.value = null
        hasOpenedScheduleModal.value = true
        isScheduleModalOpen.value = true
        return
    }
    if (kind === 'alert' && tableState.schema.value.capabilities.table_alerts) {
        alertsModalPrefill.value = null
        hasOpenedAlertsModal.value = true
        isAlertsModalOpen.value = true
    }
}

function openImportModal(): void {
    hasOpenedImport.value = true
    isImportModalOpen.value = true
}

function openScheduleModal(prefill?: {
    savedViewId?: string | null | undefined
    format?: string | undefined
    columns?: string[] | undefined
}): void {
    if (!tableState.schema.value.capabilities.scheduled_reports) {
        return
    }
    tableState.ai.clearPendingPrefill('schedule')
    scheduleModalPrefill.value = prefill ?? null
    hasOpenedScheduleModal.value = true
    isScheduleModalOpen.value = true
}

function openAlertsModal(prefill?: {
    savedViewId?: string | null | undefined
}): void {
    if (!tableState.schema.value.capabilities.table_alerts) {
        return
    }
    tableState.ai.clearPendingPrefill('alert')
    alertsModalPrefill.value = prefill ?? null
    hasOpenedAlertsModal.value = true
    isAlertsModalOpen.value = true
}

function onScheduleFromExport(payload: { format: string; columns: string[] }): void {
    closeExportModal()
    openScheduleModal(payload)
}

function openAiAssistantBar(initialPrompt?: string, mode?: AiAssistantMode): void {
    const canDiagnose = tableState.ai.canDiagnose.value
    const canAskOrPrompt =
        tableState.ai.canOpenAssistant.value || tableState.ai.canPromptLibrary.value

    let resolvedMode: AiAssistantMode | null = null
    if (mode === 'formatting') {
        if (!tableState.ai.canFormatRules.value) {
            return
        }
        resolvedMode = 'formatting'
    } else if (mode === 'action') {
        if (!tableState.ai.canProposeAction.value) {
            return
        }
        resolvedMode = 'action'
    } else if (mode === 'batch_edits') {
        if (!tableState.ai.canBatchEdit.value) {
            return
        }
        resolvedMode = 'batch_edits'
    } else if (mode === 'formula') {
        if (!tableState.ai.canAuthorFormula.value) {
            return
        }
        resolvedMode = 'formula'
    } else if (mode === 'quick-create') {
        if (!tableState.ai.canQuickCreatePrefill.value) {
            return
        }
        resolvedMode = 'quick-create'
    } else if (mode === 'diagnose') {
        if (!canDiagnose) {
            return
        }
        resolvedMode = 'diagnose'
    } else if (mode === 'query') {
        if (canAskOrPrompt) {
            resolvedMode = 'query'
        } else if (canDiagnose) {
            resolvedMode = 'diagnose'
        } else {
            return
        }
    } else {
        resolvedMode = canAskOrPrompt
            ? 'query'
            : tableState.ai.canFormatRules.value
              ? 'formatting'
              : tableState.ai.canProposeAction.value
                ? 'action'
                : tableState.ai.canBatchEdit.value
                  ? 'batch_edits'
                  : tableState.ai.canAuthorFormula.value
                    ? 'formula'
                    : tableState.ai.canQuickCreatePrefill.value
                      ? 'quick-create'
                      : canDiagnose
                        ? 'diagnose'
                        : null
        if (resolvedMode === null) {
            return
        }
    }

    aiBarMode.value = resolvedMode
    aiBarInitialMode.value = resolvedMode
    tableState.ai.setAssistantMode(resolvedMode)
    hasOpenedAiBar.value = true
    isAiBarOpen.value = true

    if (typeof initialPrompt === 'string' && initialPrompt.trim() !== '') {
        const trimmed = initialPrompt.trim()
        if (resolvedMode === 'formatting') {
            tableState.ai.setPrompt(trimmed)
            tableState.ai.setFormattingPrompt(trimmed)
            void tableState.ai.submitAiFormatting(trimmed)
        } else if (resolvedMode === 'action') {
            tableState.ai.setPrompt(trimmed)
            void tableState.ai.proposeAiAction(trimmed)
        } else if (resolvedMode === 'batch_edits') {
            tableState.ai.setBatchEditPrompt(trimmed)
            void tableState.ai.requestAiBatchEdits(trimmed)
        } else if (resolvedMode === 'diagnose' && canDiagnose) {
            tableState.ai.setPrompt(trimmed)
            const rowKeys = tableState.selectAllMatching.value
                ? tableState.selectedRowsOnPage.value.map((row) => row._key)
                : tableState.selectedKeys.value
            void tableState.ai.diagnosePrompt(trimmed, rowKeys)
        } else if (resolvedMode === 'query') {
            tableState.ai.setPrompt(trimmed)
            if (canOpenAiQueryOrPrefill.value) {
                void tableState.ai.submitAiQuery(trimmed)
            }
        }
    }
}

function closeAiAssistantBar(): void {
    const barEl = rootRef.value?.querySelector('[data-tabula-ai-assistant-bar]') ?? null
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    const wasFocusInside = Boolean(barEl && activeEl && barEl.contains(activeEl))
    isAiBarOpen.value = false
    if (wasFocusInside) {
        void nextTick(() => {
            const selectorsByPriority =
                aiBarMode.value === 'batch_edits'
                    ? [
                          '[data-tabula-ai-batch-trigger]',
                          '[data-tabula-ai-query-trigger]',
                          '[data-tabula-ai-investigate-trigger]',
                          '[data-tabula-ai-formula-trigger]',
                      ]
                    : aiBarMode.value === 'formula'
                      ? [
                            '[data-tabula-ai-formula-trigger]',
                            '[data-tabula-ai-query-trigger]',
                            '[data-tabula-ai-investigate-trigger]',
                            '[data-tabula-ai-batch-trigger]',
                        ]
                      : aiBarMode.value === 'quick-create'
                        ? [
                              '[data-tabula-quick-create-ai-trigger]',
                              '[data-tabula-ai-query-trigger]',
                              '[data-tabula-ai-investigate-trigger]',
                          ]
                        : aiBarMode.value === 'diagnose'
                          ? [
                                '[data-tabula-ai-diagnose-open]',
                                '[data-tabula-ai-query-trigger]',
                                '[data-tabula-ai-prompts-toolbar-trigger]',
                            ]
                          : [
                                '[data-tabula-ai-query-trigger]',
                                '[data-tabula-ai-diagnose-open]',
                                '[data-tabula-ai-prompts-toolbar-trigger]',
                                '[data-tabula-ai-investigate-trigger]',
                                '[data-tabula-quick-create-ai-trigger]',
                                '[data-tabula-ai-batch-trigger]',
                                '[data-tabula-ai-formula-trigger]',
                            ]

            let trigger: HTMLElement | null = null
            for (const selector of selectorsByPriority) {
                trigger = rootRef.value?.querySelector<HTMLElement>(selector) ?? null
                if (trigger !== null) {
                    break
                }
            }
            trigger?.focus()
        })
    }
}

function onOpenFormulaProposal(proposal: AiFormulaProposalResponse): void {
    activeFormulaProposal.value = proposal
    hasOpenedAiFormulaModal.value = true
    isAiFormulaModalOpen.value = true
}

function closeAiFormulaModal(): void {
    isAiFormulaModalOpen.value = false
    activeFormulaProposal.value = null
    tableState.ai.clearFormulaProposal()
}

function onFormulaSaved(): void {
    isAiFormulaModalOpen.value = false
    activeFormulaProposal.value = null
    tableState.ai.clearFormulaProposal()
}

async function focusQuickCreateFromAi(): Promise<void> {
    await nextTick()
    const formEl = rootRef.value?.querySelector<HTMLElement>('[data-tabula-quick-create]')
    if (formEl && typeof formEl.scrollIntoView === 'function') {
        formEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
    }
    quickCreateRowRef.value?.focusRecommendedTarget?.()
}

function openAiSummaryDrawer(autoRequest = true): void {
    if (!tableState.ai.canSummarize.value) {
        return
    }
    aiSummaryMode.value = 'summary'
    hasOpenedAiSummary.value = true
    isAiSummaryOpen.value = true
    if (autoRequest && tableState.ai.summaryStatus.value === 'idle') {
        void tableState.ai.requestAiSummary()
    }
}

function openAiApprovalTriage(initialPrompt?: string | null): void {
    if (!tableState.ai.canTriageApprovals.value) {
        return
    }
    const trimmed = typeof initialPrompt === 'string' ? initialPrompt.trim() : ''
    if (trimmed !== '' || tableState.ai.triageStatus.value === 'idle') {
        void tableState.ai.requestApprovalTriage(trimmed !== '' ? trimmed : null)
    }
    aiSummaryMode.value = 'approval_triage'
    hasOpenedAiSummary.value = true
    isAiSummaryOpen.value = true
}

function openAiPromptTemplate(templateId: string): void {
    const tpl = tableState.ai.promptTemplates.value.find((item) => item.id === templateId)
    if (!tpl) {
        return
    }
    if (tpl.parameters.length > 0) {
        aiBarMode.value = 'query'
        aiBarInitialMode.value = 'query'
        tableState.ai.setAssistantMode('query')
        hasOpenedAiBar.value = true
        isAiBarOpen.value = true
        tableState.ai.selectPromptTemplate(tpl.id)
        return
    }
    if (tpl.target === 'summarize') {
        if (!tableState.ai.canSummarize.value) {
            return
        }
        const runPromise = tableState.ai.runPromptTemplate(tpl, {})
        aiSummaryMode.value = 'summary'
        hasOpenedAiSummary.value = true
        isAiSummaryOpen.value = true
        void runPromise
        return
    }
    if (!tableState.ai.canOpenAssistant.value) {
        return
    }
    aiBarMode.value = 'query'
    aiBarInitialMode.value = 'query'
    tableState.ai.setAssistantMode('query')
    hasOpenedAiBar.value = true
    isAiBarOpen.value = true
    tableState.ai.selectPromptTemplate(null)
    void tableState.ai.runPromptTemplate(tpl, {})
}

function closeAiSummaryDrawer(): void {
    isAiSummaryOpen.value = false
}

function openAiSavedViewPreview(initialPrompt?: string): void {
    if (!tableState.ai.canSavedViews.value) {
        return
    }
    hasOpenedAiSavedView.value = true
    isAiSavedViewOpen.value = true
    if (typeof initialPrompt === 'string' && initialPrompt.trim() !== '') {
        tableState.ai.setSavedViewPrompt(initialPrompt.trim())
    }
}

function closeAiSavedViewPreview(): void {
    const modalEl = rootRef.value?.querySelector('[data-tabula-ai-saved-view-modal]') ?? null
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    const wasFocusInside = Boolean(modalEl && activeEl && modalEl.contains(activeEl))
    isAiSavedViewOpen.value = false
    if (wasFocusInside) {
        void nextTick(() => {
            const currentActive = typeof document !== 'undefined' ? document.activeElement : null
            if (!currentActive || currentActive === document.body) {
                const trigger = rootRef.value?.querySelector<HTMLElement>(
                    '[data-tabula-ai-saved-view-trigger]',
                )
                trigger?.focus()
            }
        })
    }
}

function onRunSummaryFollowUp(followUpPrompt: string): void {
    isAiSummaryOpen.value = false
    if (tableState.ai.canOpenAssistant.value || canOpenAiQueryOrPrefill.value) {
        openAiAssistantBar(followUpPrompt, 'query')
    }
}

function onInspectSummaryOutlier(): void {
    isAiSummaryOpen.value = false
    aiBarMode.value = 'query'
    aiBarInitialMode.value = 'query'
    tableState.ai.setAssistantMode('query')
    hasOpenedAiBar.value = true
    isAiBarOpen.value = true
}

const registeredFormattingModal = computed(() =>
    resolveComponentFromRegistries('tabula:formatting-modal', {
        local: props.components ?? props.options?.components,
        global: plugin.components,
    }),
)

function openAiFormattingPrompt(): void {
    if (!tableState.ai.canFormatRules.value) {
        return
    }
    if (slots['ai-formatting-prompt']) {
        isAiFormattingPromptOpen.value = true
        return
    }
    openFormattingModal(null, true)
}

function closeAiFormattingPrompt(): void {
    if (tableState.ai.formattingStatus.value === 'loading') {
        tableState.ai.cancelAiRequests()
    }
    isAiFormattingPromptOpen.value = false
}

function openFormattingModal(targetColumn: string | null = null, showAi = false): void {
    if (tableState.schema.value.capabilities.conditional_formatting !== true) {
        return
    }
    formattingInitialColumn.value = targetColumn
    formattingShowAiPrompt.value = showAi
    hasOpenedFormattingModal.value = true
    isFormattingModalOpen.value = true
}

function closeFormattingModal(): void {
    isFormattingModalOpen.value = false
    formattingInitialColumn.value = null
    formattingShowAiPrompt.value = false
}

watch(
    () => tableState.schema.value.capabilities.conditional_formatting,
    (enabled) => {
        if (enabled !== true) {
            closeFormattingModal()
        }
    },
)

watch(
    () => tableState.ai.canFormatRules.value,
    (allowed) => {
        if (!allowed) {
            isAiFormattingPromptOpen.value = false
        }
    },
)

function openFormulaModal(formula: FormulaColumnMetaSchema | null = null): void {
    editingFormula.value = formula
    hasOpenedFormulaModal.value = true
    isFormulaModalOpen.value = true
}

function closeFormulaModal(): void {
    isFormulaModalOpen.value = false
    editingFormula.value = null
}

function openAiWhatIfDrawer(): void {
    if (!tableState.ai.canWhatIfSimulation.value) {
        return
    }
    hasOpenedAiWhatIf.value = true
    isAiWhatIfOpen.value = true
}

function closeAiWhatIfDrawer(): void {
    isAiWhatIfOpen.value = false
}

function onWhatIfApplyScope(): void {
    tableState.ai.applyWhatIfScopeToView()
}

function onWhatIfHandoffBatchEdit({ prompt }: { prompt: string }): void {
    isAiWhatIfOpen.value = false
    if (tableState.ai.whatIfResult.value?.handoffs.filter_view.available) {
        tableState.ai.applyWhatIfScopeToView()
    }
    if (tableState.schema.value.capabilities.batch_cell_editing) {
        tableState.toggleBatchEditMode(true)
    }
    if (tableState.ai.canBatchEdit.value) {
        aiBarMode.value = 'batch_edits'
        aiBarInitialMode.value = 'batch_edits'
        tableState.ai.setAssistantMode('batch_edits')
        if (prompt.trim() !== '') {
            tableState.ai.setBatchEditPrompt(prompt.trim())
        }
        hasOpenedAiBar.value = true
        isAiBarOpen.value = true
    }
}

function onWhatIfHandoffBulkAction({ prompt }: { prompt: string }): void {
    isAiWhatIfOpen.value = false
    if (tableState.ai.whatIfResult.value?.handoffs.filter_view.available) {
        tableState.ai.applyWhatIfScopeToView()
    }
    if (tableState.ai.canProposeBulkAction.value || tableState.ai.canProposeAction.value) {
        aiBarMode.value = 'action'
        aiBarInitialMode.value = 'action'
        tableState.ai.setAssistantMode('action')
        if (prompt.trim() !== '') {
            tableState.ai.setPrompt(prompt.trim())
        }
        hasOpenedAiBar.value = true
        isAiBarOpen.value = true
    }
}
watch(
    () => tableState.schema.value.filter_layout,
    (layout) => {
        isSidebarOpen.value = layout === 'sidebar'
    },
)

let mediaQueryList: MediaQueryList | null = null
let mediaQueryCleanup: (() => void) | null = null

function updateMobileViewport(): void {
    if (typeof window === 'undefined') {
        isMobileViewport.value = false
        return
    }
    const maxPx = resolveMobileBreakpointMaxPx(tableState.schema.value.mobile_layout?.breakpoint)
    if (mediaQueryList) {
        isMobileViewport.value = mediaQueryList.matches
    } else {
        isMobileViewport.value = window.innerWidth <= maxPx
    }
}

function attachMediaListener(): void {
    mediaQueryCleanup?.()
    mediaQueryCleanup = null
    mediaQueryList = null

    if (typeof window === 'undefined') {
        return
    }
    const maxPx = resolveMobileBreakpointMaxPx(tableState.schema.value.mobile_layout?.breakpoint)
    if (typeof window.matchMedia === 'function') {
        const mql = window.matchMedia(`(max-width: ${maxPx}px)`)
        mediaQueryList = mql
        const onChange = (event: MediaQueryListEvent) => {
            isMobileViewport.value = event.matches
        }
        isMobileViewport.value = mql.matches
        mql.addEventListener('change', onChange)
        mediaQueryCleanup = () => mql.removeEventListener('change', onChange)
    } else {
        const onResize = () => updateMobileViewport()
        updateMobileViewport()
        window.addEventListener('resize', onResize)
        mediaQueryCleanup = () => window.removeEventListener('resize', onResize)
    }
}

onMounted(() => {
    attachMediaListener()
})

watch(
    () => tableState.schema.value.mobile_layout?.breakpoint,
    () => {
        attachMediaListener()
    },
)

onScopeDispose(() => {
    disconnectInfiniteObserver()
    mediaQueryCleanup?.()
    mediaQueryCleanup = null
    mediaQueryList = null
})

watch(
    () => tableState.error.value,
    (nextErr) => {
        if (nextErr) {
            emit('error', nextErr)
        }
    },
)

const showViewsBar = computed(() => {
    const caps = tableState.schema.value.capabilities
    return (
        caps.saved_views ||
        caps.shareable_snapshots ||
        caps.frozen_snapshots === true ||
        tableState.views.value.length > 0 ||
        Boolean(tableState.ai?.canSavedViews.value)
    )
})

const themeName = computed(() => tableState.schema.value.theme ?? 'default')
const isMinimal = computed(() => isMinimalTheme(tableState.schema.value))
const effectiveUi = computed(() =>
    mergeDataTableUiClasses(
        isMinimal.value ? MINIMAL_THEME_UI : undefined,
        tableState.schema.value.theme !== undefined
            ? plugin.themes[tableState.schema.value.theme]
            : undefined,
        props.ui,
    ),
)

const rootClasses = computed(() => {
    const themeClasses =
        tableState.schema.value.theme !== undefined
            ? plugin.themes[tableState.schema.value.theme]?.root
            : undefined
    const base = isMinimal.value
        ? 'overflow-hidden p-0 border-0 shadow-none bg-transparent text-tabula-text'
        : props.variant === 'embedded'
          ? 'overflow-hidden bg-tabula-surface text-tabula-text'
          : 'overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-tabula-text shadow-xs'
    return [base, themeClasses, props.ui?.root]
})

const liveStatusText = computed(() => {
    if (tableState.isFetching.value) {
        return translate(tableState.schema.value, plugin.t, 'accessibility.loading')
    }
    const total = tableState.meta.value.total
    if (total === null) {
        return `${tableState.rows.value.length} rows displayed`
    }
    return tableState.meta.value.mode === 'offset' && tableState.meta.value.total_capped
        ? `${total}+ total results`
        : `${total} total results`
})

const useBuiltInTableGrid = computed<boolean>(
    () => tableState.viewMode.value === 'table' && !hasCustomTableViewOverride.value,
)

const activeViewProps = computed<Record<string, unknown>>(() => {
    const baseProps = tableState.activeViewMode.value?.props ?? {}
    const sanitizedOptions = sanitizeViewOptions(tableState.queryState.value.view_options)
    if (!sanitizedOptions) {
        return baseProps
    }
    const merged: Record<string, unknown> = {
        ...baseProps,
        ...sanitizedOptions,
    }
    if (
        typeof sanitizedOptions['group_by'] === 'string' &&
        sanitizedOptions['group_by'] !== '' &&
        sanitizedOptions['group_by'] !== baseProps['group_by']
    ) {
        delete merged['columns']
    }
    return merged
})

const fxNotice = computed<{
    stale: boolean
    unconvertibleCount: number
    missingPairsText: string
    reportingCurrency: string
    canSwitchToNative: boolean
} | null>(() => {
    const fx = tableState.fxMeta.value
    if (!fx || (!fx.stale && fx.unconvertible_count <= 0)) {
        return null
    }
    return {
        stale: fx.stale,
        unconvertibleCount: fx.unconvertible_count,
        missingPairsText: fx.missing_rates.join(', '),
        reportingCurrency:
            fx.reporting_currency ?? tableState.schema.value.fx?.default_currency ?? '',
        canSwitchToNative:
            tableState.canToggleCurrency.value &&
            tableState.schema.value.fx?.allow_native === true &&
            tableState.currency.value !== 'native',
    }
})

function onUpdateViewOptions(nextOptions: Record<string, ViewOptionValue>): void {
    tableState.setViewOptions(nextOptions)
}

async function onSwitchCurrencyToNative(): Promise<void> {
    tableState.setCurrency('native')
    await nextTick()
    rootRef.value?.querySelector<HTMLElement>('[data-tabula-currency-trigger]')?.focus()
}

function onPivotDrillThrough(payload: PivotDrillThroughPayload): void {
    tableState.drillThroughPivotCell(payload)
}

const isVirtualized = computed<boolean>(
    () =>
        tableState.schema.value.virtualization?.enabled === true &&
        tableState.schema.value.pagination_mode === 'none',
)

const effectiveMaxHeight = computed<string | null>(
    () =>
        normalizeMaxHeight(
            props.maxHeight !== undefined ? props.maxHeight : tableState.schema.value.max_height,
        ) ?? (isVirtualized.value ? '600px' : null),
)

const isInfiniteScrollEnabled = computed<boolean>(
    () =>
        tableState.schema.value.pagination_mode === 'load_more' &&
        tableState.schema.value.auto_load_on_scroll === true,
)

const useTableGridScrollRoot = computed<boolean>(
    () =>
        useBuiltInTableGrid.value &&
        !useMobileCards.value &&
        effectiveMaxHeight.value !== null,
)

let infiniteObserver: IntersectionObserver | null = null

function disconnectInfiniteObserver(): void {
    infiniteObserver?.disconnect()
    infiniteObserver = null
}

watch(
    [
        isInfiniteScrollEnabled,
        useTableGridScrollRoot,
        infiniteSentinelRef,
        () => tableGridRef.value?.scrollContainerEl ?? null,
    ],
    ([enabled, useGridRoot, sentinelEl, scrollRoot]) => {
        disconnectInfiniteObserver()
        if (!enabled || !sentinelEl || typeof IntersectionObserver === 'undefined') {
            return
        }
        if (useGridRoot && !scrollRoot) {
            return
        }
        infiniteObserver = new IntersectionObserver(
            (entries) => {
                const hasIntersecting = entries.some((entry) => entry.isIntersecting)
                if (
                    hasIntersecting &&
                    tableState.canLoadMore.value &&
                    !tableState.isLoadingMore.value &&
                    !tableState.isFetching.value
                ) {
                    void tableState.loadMore()
                }
            },
            {
                root: useGridRoot ? scrollRoot : null,
                rootMargin: '200px 0px',
                threshold: 0,
            },
        )
        infiniteObserver.observe(sentinelEl)
    },
    { flush: 'post', immediate: true },
)

const chartSlotNames = computed<Array<`chart-${string}`>>(() =>
    getPrefixedSlotNames(slots, 'chart-'),
)
const cellSlotNames = computed<Array<`cell-${string}`>>(() =>
    getPrefixedSlotNames(slots, 'cell-'),
)
const headerSlotNames = computed<Array<`header-${string}`>>(() =>
    getPrefixedSlotNames(slots, 'header-'),
)
const filterSlotNames = computed<Array<`filter-${string}`>>(() =>
    getFilterSlotNames(slots),
)
const summarySlotNames = computed<Array<`summary-${string}`>>(() =>
    getPrefixedSlotNames(slots, 'summary-'),
)

function onRowClick(row: TableRow<TCells>, event?: MouseEvent): void {
    if (!event || typeof row !== 'object' || row === null || !('_key' in row)) {
        return
    }
    emit('row-click', row, event)
}

function onSidebarFilterUpdate(key: string, value: FilterValue): void {
    tableState.setFilter(key, value)
}

function onRootKeydown(event: KeyboardEvent): void {
    tableState.handleTableKeydown(event, {
        focusSearch: () => toolbarRef.value?.focusSearch(),
    })
}
</script>

<template>
    <section
        ref="rootEl"
        :data-tabula-table="tableState.schema.value.name"
        :data-tabula-theme="themeName"
        :data-tabula-density="tableState.density.value"
        :dir="resolveEffectiveDir(tableState.schema.value.dir)"
        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.table_label')"
        tabindex="-1"
        :class="rootClasses"
        @keydown="onRootKeydown"
    >
        <p class="sr-only" role="status" aria-live="polite">
            {{ liveStatusText }}
        </p>

        <p
            v-if="tableState.ai.canTriageApprovals.value"
            role="status"
            aria-live="polite"
            data-tabula-ai-triage-handoff-notice
            :class="
                tableState.ai.triageHandoffNotice.value && !isAiSummaryOpen
                    ? 'border-b border-tabula-border bg-sky-50/70 px-4 py-2 text-xs font-medium text-sky-900 dark:bg-sky-950/30 dark:text-sky-200 sm:px-5'
                    : 'sr-only'
            "
        >
            {{ tableState.ai.triageHandoffNotice.value ?? '' }}
        </p>

        <TableViewsBar
            v-if="showViewsBar"
            :table="tableState"
            :ui="effectiveUi"
            @open-schedule="openScheduleModal({ savedViewId: $event })"
            @open-alerts="openAlertsModal({ savedViewId: $event })"
            @open-ai-saved-view="openAiSavedViewPreview()"
            @open-frozen-snapshots="openFrozenSnapshotsModal()"
        />

        <TableFrozenSnapshotBanner
            v-if="
                tableState.schema.value.capabilities.frozen_snapshots === true &&
                tableState.frozenSnapshots?.isArchiveMode.value
            "
            :table="tableState"
            :ui="effectiveUi"
            @open-sign-off="openFrozenSnapshotsModal($event)"
            @open-diff="openFrozenDiffModal()"
        />

        <TableRealtimeBanner
            v-if="tableState.pendingUpdatesCount.value > 0"
            :table="tableState"
            :ui="effectiveUi"
        />

        <slot
            v-if="slots.tabs"
            name="tabs"
            :tabs="tableState.schema.value.tabs"
            :active-tab="tableState.activeTab.value"
            :set-tab="tableState.setTab"
            :tab-counts="tableState.dynamic.value.tab_counts"
        />
        <TableTabsBar v-else :table="tableState" :ui="effectiveUi" />

        <slot v-if="slots.toolbar" name="toolbar" :table="tableState" />
        <TableToolbar
            v-else
            ref="toolbarEl"
            :table="tableState"
            :ui="effectiveUi"
            :sidebar-open="isSidebarOpen"
            @open-export="openExportModal"
            @open-import="openImportModal"
            @open-schedule="openScheduleModal()"
            @open-alerts="openAlertsModal()"
            @open-formatting="openFormattingModal()"
            @open-formula-builder="openFormulaModal"
            @toggle-sidebar="isSidebarOpen = !isSidebarOpen"
            @open-ai-query="openAiAssistantBar(undefined, tableState.ai.canOpenAssistant.value || tableState.ai.canPromptLibrary.value ? 'query' : undefined)"
            @open-ai-summary="openAiSummaryDrawer()"
            @open-ai-batch-edits="openAiAssistantBar(undefined, 'batch_edits')"
            @open-ai-formula="openAiAssistantBar(undefined, 'formula')"
            @open-ai-investigate="openAiAssistantBar()"
            @open-ai-what-if="openAiWhatIfDrawer()"
            @open-ai-triage="openAiApprovalTriage()"
            @open-ai-diagnose="openAiAssistantBar(undefined, 'diagnose')"
        >
            <template v-if="slots.filters" #filters="slotProps">
                <slot name="filters" v-bind="slotProps" />
            </template>
            <template v-if="slots['toolbar-actions']" #toolbar-actions="slotProps">
                <slot name="toolbar-actions" v-bind="slotProps" />
            </template>
            <template v-for="slotName in filterSlotNames" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableToolbar>

        <slot
            v-if="slots['ai-bar']"
            name="ai-bar"
            :table="tableState"
            :ai="tableState.ai"
        />
        <TableAiAssistantBar
            v-else-if="
                hasOpenedAiBar &&
                tableState.schema.value.ai !== null &&
                tableState.schema.value.ai !== undefined &&
                canOpenAiBar
            "
            v-model:mode="aiBarMode"
            :table="tableState"
            :open="isAiBarOpen"
            :initial-mode="aiBarInitialMode"
            :hide-diagnostics-panel="Boolean(slots['ai-diagnostics'])"
            :ui="effectiveUi"
            @close="closeAiAssistantBar"
            @open-formula-proposal="onOpenFormulaProposal"
            @open-ai-saved-view="(prompt) => openAiSavedViewPreview(prompt)"
            @focus-quick-create="focusQuickCreateFromAi"
            @open-prefill="onOpenAiPrefill"
            @open-ai-triage="openAiApprovalTriage($event)"
            @open-ai-summary="openAiSummaryDrawer(false)"
            @open-ai-what-if="openAiWhatIfDrawer()"
        />

        <TableAiCompoundCard
            v-if="
                hasOpenedAiCompound &&
                tableState.schema.value.capabilities.ai_compound_proposals
            "
            :table="tableState"
            :ui="effectiveUi"
            @open-saved-view="openAiSavedViewPreview()"
            @edit-formatting-in-modal="openFormattingModal()"
        />

        <slot
            v-if="slots['ai-formatting-prompt']"
            name="ai-formatting-prompt"
            :table="tableState"
            :ai="tableState.ai"
            :open="isAiFormattingPromptOpen"
            :close="closeAiFormattingPrompt"
        />

        <slot
            v-if="slots['ai-formatting-preview']"
            name="ai-formatting-preview"
            :table="tableState"
            :ai="tableState.ai"
            :edit-in-modal="openFormattingModal"
        />
        <TableAiFormattingPreviewBanner
            v-else-if="
                tableState.ai.canFormatRules.value &&
                (tableState.ai.formattingStatus.value === 'preview' ||
                    tableState.ai.formattingStatus.value === 'saving' ||
                    tableState.ai.formattingStatus.value === 'saved' ||
                    tableState.ephemeralFormattingRules.value.length > 0)
            "
            :table="tableState"
            :ui="effectiveUi"
            @edit-in-modal="openFormattingModal()"
        />

        <slot
            v-if="slots['ai-diagnostics']"
            name="ai-diagnostics"
            :table="tableState"
            :ai="tableState.ai"
        />
        <div
            v-else-if="
                !isAiBarOpen &&
                tableState.ai.canDiagnose.value &&
                tableState.ai.diagnosticStatus.value !== 'idle'
            "
            class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 sm:px-5 [&>*:first-child]:mt-0"
        >
            <TableAiDiagnosticsPanel
                :table="tableState"
                :ui="effectiveUi"
                :show-undo-fallback="true"
            />
        </div>

        <slot
            v-if="slots['filter-chips']"
            name="filter-chips"
            :chips="tableState.activeFilterChips.value"
            :clear-filter="tableState.clearFilter"
            :clear-all="tableState.clearAllFilters"
        />
        <TableFilterChips
            v-else
            :chips="tableState.activeFilterChips.value"
            :schema="tableState.schema.value"
            :ui="effectiveUi"
            @clear-all="tableState.clearAllFilters()"
        />

        <TableChartStrip
            v-if="tableState.schema.value.charts_enabled || tableState.composedCharts.value.length > 0"
            :table="tableState"
            :ui="effectiveUi"
        >
            <template v-for="slotName in chartSlotNames" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableChartStrip>

        <div
            v-if="fxNotice !== null"
            data-tabula-fx-notice
            role="status"
            aria-live="polite"
            class="flex flex-wrap items-center justify-between gap-2 border-b border-amber-300/80 bg-amber-50/80 px-4 py-2 text-xs text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200 sm:px-5"
        >
            <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                <component :is="alertIcon" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                <span v-if="fxNotice.stale" data-tabula-fx-stale>
                    {{ translate(tableState.schema.value, plugin.t, 'fx.stale_warning') }}
                </span>
                <span v-if="fxNotice.unconvertibleCount > 0" data-tabula-fx-unconvertible>
                    {{
                        translate(tableState.schema.value, plugin.t, 'fx.unconvertible_count', {
                            count: fxNotice.unconvertibleCount,
                            currency: fxNotice.reportingCurrency,
                        })
                    }}
                </span>
                <span v-if="fxNotice.missingPairsText !== ''" class="opacity-85">
                    ({{
                        translate(tableState.schema.value, plugin.t, 'fx.missing_rates', {
                            pairs: fxNotice.missingPairsText,
                        })
                    }})
                </span>
            </div>
            <button
                v-if="fxNotice.canSwitchToNative"
                type="button"
                data-tabula-fx-switch-native
                class="inline-flex min-h-7 shrink-0 items-center rounded-md border border-amber-400/80 bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-amber-600/80"
                @click="onSwitchCurrencyToNative"
            >
                {{ translate(tableState.schema.value, plugin.t, 'fx.switch_to_native') }}
            </button>
        </div>

        <template v-if="tableState.isError.value && tableState.error.value !== null">
            <slot
                v-if="slots.error"
                name="error"
                :error="tableState.error.value"
                :retry="tableState.retry"
            />
            <TableErrorBanner
                v-else
                :error="tableState.error.value"
                :schema="tableState.schema.value"
                :ui="effectiveUi"
                @retry="tableState.retry()"
            />
        </template>

        <slot
            v-if="slots['bulk-bar']"
            name="bulk-bar"
            :table="tableState"
        />
        <TableBulkBar
            v-else
            :table="tableState"
            :ui="effectiveUi"
            @open-ai-action="openAiAssistantBar(undefined, 'action')"
        />

        <TableBulkPartialFailureNotice
            v-if="tableState.lastBulkPartialFailures.value !== null"
            :failures="tableState.lastBulkPartialFailures.value"
            :ui="effectiveUi"
            @dismiss="tableState.dismissBulkPartialFailures()"
        />

        <template
            v-if="
                tableState.schema.value.quick_create !== null &&
                tableState.schema.value.quick_create.position === 'top'
            "
        >
            <slot
                v-if="slots['quick-create']"
                name="quick-create"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
            />
            <TableQuickCreateRow
                v-else
                ref="quickCreateRowEl"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
                :ui="effectiveUi"
            />
        </template>

        <div
            v-if="tableState.isLinkedEmpty.value"
            data-tabula-linked-empty
            class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-4 py-6 text-center text-xs text-tabula-muted"
        >
            Select a record in "{{ tableState.schema.value.linked_from?.source_table }}" to view related rows.
        </div>

        <div
            v-else
            class="flex flex-col md:flex-row"
            :class="tableState.isPlaceholderData.value ? 'opacity-75 transition-opacity' : ''"
        >
            <aside
                v-if="
                    tableState.schema.value.filter_layout === 'sidebar' &&
                    isSidebarOpen &&
                    tableState.schema.value.filters.length > 0 &&
                    !slots.filters
                "
                data-tabula-filter-sidebar
                class="w-full shrink-0 border-b border-tabula-border bg-tabula-surface-subtle/40 p-4 md:w-64 md:border-b-0 md:border-e"
                :class="effectiveUi?.sidebar"
            >
                <TableFilters
                    :filters="tableState.schema.value.filters"
                    :values="tableState.queryState.value.filters"
                    :schema="tableState.schema.value"
                    :ui="effectiveUi"
                    :fetch-options="tableState.fetchFilterOptions"
                    :options-cache="tableState.filterOptionsCache.value"
                    :loading-options="tableState.loadingFilterOptions.value"
                    :options-has-more="tableState.filterOptionsHasMore.value"
                    :options-error="tableState.filterOptionsError.value"
                    @update:filter="onSidebarFilterUpdate"
                >
                    <template v-for="slotName in filterSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                </TableFilters>
            </aside>

            <div class="min-w-0 flex-1">
                <TableMobileCards
                    v-if="useBuiltInTableGrid && useMobileCards"
                    :table="tableState"
                    :components="resolvedOptions.components"
                    :ui="effectiveUi"
                    @row-click="onRowClick"
                    @open-ai-diagnostics="openAiAssistantBar(undefined, 'diagnose')"
                >
                    <template v-if="slots['mobile-card']" #mobile-card="slotProps">
                        <slot name="mobile-card" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-actions']" #row-actions="slotProps">
                        <slot name="row-actions" v-bind="slotProps" />
                    </template>
                    <template v-if="slots.empty" #empty="slotProps">
                        <slot name="empty" v-bind="slotProps" />
                    </template>
                </TableMobileCards>

                <TableFindReplaceBar
                    v-if="
                        hasOpenedFindReplaceBar &&
                        useBuiltInTableGrid &&
                        !useMobileCards &&
                        tableState.schema.value.capabilities.find_replace === true
                    "
                    :find-replace="findReplace"
                    :schema="tableState.schema.value"
                    :loaded-row-count="findReplace.loadedRowCount.value"
                    :has-selection="hasFindSelection"
                    :can-replace="findReplace.canReplace.value"
                    :ui="effectiveUi"
                />

                <TableGrid
                    v-if="useBuiltInTableGrid && !useMobileCards"
                    ref="tableGridEl"
                    :table="tableState"
                    :components="resolvedOptions.components"
                    :ui="effectiveUi"
                    :top-scrollbar="props.topScrollbar"
                    :max-height="props.maxHeight"
                    :find-replace="findReplace"
                    @row-click="onRowClick"
                    @row-contextmenu="onRowContextMenu"
                    @open-formatting="openFormattingModal($event)"
                    @open-ai-diagnostics="openAiAssistantBar(undefined, 'diagnose')"
                >
                    <template v-for="slotName in cellSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in headerSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in filterSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in summarySlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-actions']" #row-actions="slotProps">
                        <slot name="row-actions" v-bind="slotProps" />
                    </template>
                    <template v-if="slots.empty" #empty="slotProps">
                        <slot name="empty" v-bind="slotProps" />
                    </template>
                    <template v-if="isInfiniteScrollEnabled && useTableGridScrollRoot" #scroll-footer>
                        <div
                            ref="infiniteSentinelEl"
                            data-tabula-infinite-sentinel
                            aria-hidden="true"
                            class="sticky start-0 h-px w-full"
                        />
                    </template>
                </TableGrid>

                <component
                    :is="tableState.resolveViewModeComponent()"
                    v-else-if="!useBuiltInTableGrid"
                    :table="tableState"
                    :rows="tableState.rows.value"
                    :schema="tableState.schema.value"
                    :meta="tableState.meta.value"
                    :view-props="activeViewProps"
                    :view-options="tableState.queryState.value.view_options"
                    :pivot="tableState.pivot.value"
                    :is-fetching="tableState.isFetching.value"
                    :is-placeholder-data="tableState.isPlaceholderData.value"
                    :resolve-cell-component="tableState.resolveCellComponent"
                    :invoke-cell-interaction="tableState.invokeCellInteraction"
                    :invoke-view-mode-action="tableState.invokeViewModeAction"
                    :trigger-row-action="tableState.triggerRowAction"
                    :components="resolvedOptions.components"
                    :ui="effectiveUi"
                    :top-scrollbar="props.topScrollbar"
                    :max-height="props.maxHeight"
                    @row-click="onRowClick"
                    @row-contextmenu="onRowContextMenu"
                    @update:view-options="onUpdateViewOptions"
                    @drill-through="onPivotDrillThrough"
                >
                    <template v-for="slotName in cellSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in headerSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in filterSlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in summarySlotNames" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-actions']" #row-actions="slotProps">
                        <slot name="row-actions" v-bind="slotProps" />
                    </template>
                    <template v-if="slots.empty" #empty="slotProps">
                        <slot name="empty" v-bind="slotProps" />
                    </template>
                    <template v-if="isInfiniteScrollEnabled && useTableGridScrollRoot" #scroll-footer>
                        <div
                            ref="infiniteSentinelEl"
                            data-tabula-infinite-sentinel
                            aria-hidden="true"
                            class="sticky start-0 h-px w-full"
                        />
                    </template>
                </component>

                <div
                    v-if="isInfiniteScrollEnabled && !useTableGridScrollRoot"
                    ref="infiniteSentinelEl"
                    data-tabula-infinite-sentinel
                    aria-hidden="true"
                    class="h-px w-full"
                />
            </div>
        </div>

        <template
            v-if="
                tableState.schema.value.quick_create !== null &&
                tableState.schema.value.quick_create.position !== 'top'
            "
        >
            <slot
                v-if="slots['quick-create']"
                name="quick-create"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
            />
            <TableQuickCreateRow
                v-else
                ref="quickCreateRowEl"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
                :ui="effectiveUi"
            />
        </template>

        <TableBatchEditBar
            v-if="
                tableState.schema.value.capabilities.batch_cell_editing &&
                (tableState.isBatchEditMode.value ||
                    tableState.hasUnsavedChanges.value ||
                    tableState.isOffline.value ||
                    tableState.batchCommitError.value !== null)
            "
            :table="tableState"
            :ui="effectiveUi"
        />

        <slot
            v-if="slots.pagination"
            name="pagination"
            :meta="tableState.meta.value"
            :table="tableState"
        />
        <TablePagination
            v-else
            :meta="tableState.meta.value"
            :per-page="tableState.queryState.value.per_page"
            :schema="tableState.schema.value"
            :is-loading-more="tableState.isLoadingMore.value"
            :date-paginated="tableState.isDatePaginated.value"
            :query-state="tableState.queryState.value"
            :virtual-window="tableState.virtualWindow"
            :ui="effectiveUi"
            @first-page="tableState.firstPage()"
            @previous-page="tableState.previousPage()"
            @next-page="tableState.nextPage()"
            @load-more="tableState.loadMore()"
            @last-page="tableState.lastPage()"
            @update:per-page="tableState.setPerPage($event)"
            @previous-date-window="tableState.previousDateWindow()"
            @next-date-window="tableState.nextDateWindow()"
            @today-date-window="tableState.goToTodayDateWindow()"
            @update:date-period="tableState.setDatePeriod($event)"
        />

        <TableDebugFooter
            :debug="tableState.debug.value"
            :transport-mode="tableState.transportMode.value"
            :ui="effectiveUi"
        />

        <TableActionModal
            v-if="hasOpenedActionModal && tableState.ai.actionProposal.value === null"
            :table="tableState"
            :ui="effectiveUi"
        >
            <template v-if="slots['action-dry-run-preview']" #action-dry-run-preview="slotProps">
                <slot name="action-dry-run-preview" v-bind="slotProps" />
            </template>
        </TableActionModal>
        <TableBreakGlassRevealModal
            v-if="hasOpenedBreakGlassModal"
            :table="tableState"
            :ui="effectiveUi"
        />
        <slot
            v-if="slots['ai-action-confirm-modal']"
            name="ai-action-confirm-modal"
            :table="tableState"
            :ai="tableState.ai"
            :proposal="tableState.ai.actionProposal.value"
        />
        <TableAiActionConfirmModal
            v-else-if="hasOpenedAiActionConfirm"
            :table="tableState"
            :ui="effectiveUi"
        />
        <TableManagedModal
            v-if="hasOpenedManagedModal"
            :table="tableState"
            :components="resolvedOptions.components"
            :ui="effectiveUi"
        />
        <TableSlideOverDrawer
            v-if="hasOpenedDrawer"
            :table="tableState"
            :components="resolvedOptions.components"
            :ui="effectiveUi"
        >
            <template v-if="slots['row-detail']" #row-detail="slotProps">
                <slot name="row-detail" v-bind="slotProps" />
            </template>
        </TableSlideOverDrawer>
        <TableChangeHistoryDrawer
            v-if="hasOpenedChangeHistoryDrawer"
            :table="tableState"
            :ui="effectiveUi"
        />
        <TableCommentsDrawer
            v-if="tableState.comments.isEnabled.value && hasOpenedCommentsDrawer"
            :table="tableState"
            :ui="effectiveUi"
        />
        <TableCellCommentPopover
            v-if="tableState.comments.isEnabled.value && hasOpenedCommentsPopover"
            :table="tableState"
            :ui="effectiveUi"
        />
        <TableDocumentPreviewDrawer
            v-if="hasOpenedAttachmentDrawer"
            :table="tableState"
            :ui="effectiveUi"
        />
        <TableExportModal
            v-if="hasOpenedExport"
            :table="tableState"
            :open="isExportModalOpen"
            :prefill="tableState.ai.pendingExportPrefill.value"
            :ui="effectiveUi"
            @close="closeExportModal"
            @clear-prefill="tableState.ai.clearPendingPrefill('export')"
            @schedule-export="onScheduleFromExport"
        />
        <component
            :is="scheduleModalComponent"
            v-if="
                hasOpenedScheduleModal &&
                scheduleModalComponent !== null &&
                tableState.schema.value.capabilities.scheduled_reports
            "
            :table="tableState"
            :open="isScheduleModalOpen"
            :prefill="effectiveScheduleModalPrefill"
            :ui="effectiveUi"
            @close="closeScheduleModal"
            @clear-prefill="clearSchedulePrefill"
        />
        <component
            :is="alertsModalComponent"
            v-if="
                hasOpenedAlertsModal &&
                alertsModalComponent !== null &&
                tableState.schema.value.capabilities.table_alerts
            "
            :table="tableState"
            :open="isAlertsModalOpen"
            :prefill="effectiveAlertsModalPrefill"
            :ui="effectiveUi"
            @close="closeAlertsModal"
            @clear-prefill="clearAlertsPrefill"
        />
        <TableImportModal
            v-if="hasOpenedImport"
            :table="tableState"
            :open="isImportModalOpen"
            :ui="effectiveUi"
            @close="isImportModalOpen = false"
        />
        <TableUndoToast :table="tableState" :ui="effectiveUi" />
        <TableCommandPalette
            v-if="tableState.isCommandPaletteOpen.value || hasOpenedCommandPalette"
            :table="tableState"
            :open="tableState.isCommandPaletteOpen.value"
            :ui="effectiveUi"
            @close="tableState.closeCommandPalette()"
            @open-export="openExportModal()"
            @open-import="openImportModal()"
            @open-formatting="openFormattingModal()"
            @open-find="openFindBar('find')"
            @open-find-replace="openFindBar('replace')"
            @open-ai-query="(prompt) => openAiAssistantBar(prompt, 'query')"
            @open-ai-action="openAiAssistantBar(undefined, 'action')"
            @open-ai-summary="openAiSummaryDrawer()"
            @open-ai-batch-edits="openAiAssistantBar(undefined, 'batch_edits')"
            @open-ai-formatting="openAiFormattingPrompt()"
            @open-ai-formula="openAiAssistantBar(undefined, 'formula')"
            @open-ai-saved-view="openAiSavedViewPreview()"
            @open-ai-quick-create="openAiAssistantBar(undefined, 'quick-create')"
            @open-ai-investigate="openAiAssistantBar()"
            @open-ai-what-if="openAiWhatIfDrawer()"
            @open-ai-triage="openAiApprovalTriage()"
            @open-ai-diagnose="openAiAssistantBar(undefined, 'diagnose')"
            @open-ai-prompt="openAiPromptTemplate"
        />
        <slot
            v-if="slots['formatting-modal']"
            name="formatting-modal"
            :table="tableState"
            :open="isFormattingModalOpen"
            :close="closeFormattingModal"
        />
        <component
            :is="registeredFormattingModal"
            v-else-if="hasOpenedFormattingModal && registeredFormattingModal !== null"
            :table="tableState"
            :open="isFormattingModalOpen"
            :initial-target-column="formattingInitialColumn"
            :initial-show-ai-prompt="formattingShowAiPrompt"
            :ui="effectiveUi"
            @close="closeFormattingModal"
        />
        <TableFormattingRulesModal
            v-else-if="
                tableState.schema.value.capabilities.conditional_formatting &&
                hasOpenedFormattingModal
            "
            :table="tableState"
            :open="isFormattingModalOpen"
            :initial-target-column="formattingInitialColumn"
            :initial-show-ai-prompt="formattingShowAiPrompt"
            :ui="effectiveUi"
            @close="closeFormattingModal"
        />
        <slot
            v-if="slots['ai-summary']"
            name="ai-summary"
            :table="tableState"
            :ai="tableState.ai"
        />
        <TableAiSummaryDrawer
            v-else-if="
                hasOpenedAiSummary &&
                tableState.schema.value.ai !== null &&
                (tableState.schema.value.capabilities.ai_summarize ||
                    tableState.schema.value.capabilities.ai_approval_triage)
            "
            :table="tableState"
            :open="isAiSummaryOpen"
            :initial-mode="aiSummaryMode"
            :ui="effectiveUi"
            @close="closeAiSummaryDrawer"
            @run-follow-up="onRunSummaryFollowUp"
            @inspect-outlier="onInspectSummaryOutlier"
        />
        <slot
            v-if="slots['ai-what-if']"
            name="ai-what-if"
            :table="tableState"
            :ai="tableState.ai"
        />
        <TableAiWhatIfDrawer
            v-else-if="
                hasOpenedAiWhatIf &&
                tableState.schema.value.ai !== null &&
                tableState.schema.value.capabilities.ai_what_if_simulation
            "
            :table="tableState"
            :open="isAiWhatIfOpen"
            :ui="effectiveUi"
            @close="closeAiWhatIfDrawer"
            @apply-scope="onWhatIfApplyScope"
            @handoff-batch-edit="onWhatIfHandoffBatchEdit"
            @handoff-bulk-action="onWhatIfHandoffBulkAction"
        />
        <slot
            v-if="slots['ai-saved-view']"
            name="ai-saved-view"
            :table="tableState"
            :ai="tableState.ai"
            :open="isAiSavedViewOpen"
            :close="closeAiSavedViewPreview"
        />
        <TableAiSavedViewPreview
            v-else-if="
                hasOpenedAiSavedView &&
                tableState.schema.value.ai !== null &&
                tableState.schema.value.capabilities.ai_saved_views
            "
            :table="tableState"
            :open="isAiSavedViewOpen"
            :ui="effectiveUi"
            @close="closeAiSavedViewPreview"
        />
        <TableRowContextMenu
            v-if="hasOpenedContextMenu"
            :table="tableState"
            :row="contextMenuState?.row ?? null"
            :x="contextMenuState?.x ?? 0"
            :y="contextMenuState?.y ?? 0"
            :column-key="contextMenuState?.columnKey ?? null"
            :anchor-el="contextMenuState?.anchorEl ?? null"
            :ui="effectiveUi"
            @close="contextMenuState = null"
        />
        <TableCompareRowsModal
            v-if="hasOpenedCompareModal"
            :table="tableState"
            :ui="effectiveUi"
        />
        <template v-if="slots['record-merge-modal']">
            <slot
                v-if="tableState.merge && tableState.merge.isOpen.value"
                name="record-merge-modal"
                :table="tableState"
                :merge="tableState.merge"
                :close="() => tableState.closeMergeModal?.()"
            />
        </template>
        <TableRecordMergeModal
            v-else-if="hasOpenedMergeModal"
            :table="tableState"
            :ui="effectiveUi"
        />
        <template v-if="slots['hygiene-drawer']">
            <slot
                v-if="tableState.hygiene.isDrawerOpen.value"
                name="hygiene-drawer"
                :table="tableState"
                :hygiene="tableState.hygiene"
                :close="() => tableState.hygiene.closeDrawer()"
            />
        </template>
        <TableHygieneDrawer
            v-else-if="
                hasOpenedHygieneDrawer &&
                (tableState.schema.value.capabilities.data_hygiene ||
                    tableState.schema.value.capabilities.duplicate_detection)
            "
            :hygiene="tableState.hygiene"
            :schema="tableState.schema.value"
            :open="tableState.hygiene.isDrawerOpen.value"
            :ui="effectiveUi"
            @close="tableState.hygiene.closeDrawer()"
            @review-merge="onHygieneReviewMerge"
            @fix-inline="onHygieneFixInline"
            @fix-action="onHygieneFixAction"
        />
        <TableFormulaBuilderModal
            v-if="hasOpenedFormulaModal"
            :table="tableState"
            :open="isFormulaModalOpen"
            :formula="editingFormula"
            :ui="effectiveUi"
            @close="closeFormulaModal"
        />
        <TableAiFormulaModal
            v-if="hasOpenedAiFormulaModal"
            :table="tableState"
            :open="isAiFormulaModalOpen"
            :initial-proposal="activeFormulaProposal"
            :ui="effectiveUi"
            @close="closeAiFormulaModal"
            @saved="onFormulaSaved"
        />
        <TableFrozenSnapshotsModal
            v-if="
                hasOpenedFrozenSnapshotsModal &&
                tableState.schema.value.capabilities.frozen_snapshots === true
            "
            :table="tableState"
            :open="isFrozenSnapshotsModalOpen"
            :initial-sign-off-id="frozenInitialSignOffId"
            :ui="effectiveUi"
            @close="closeFrozenSnapshotsModal"
            @clear-initial-sign-off="frozenInitialSignOffId = null"
        />
        <TableFrozenSnapshotDiffModal
            v-if="
                hasOpenedFrozenDiffModal &&
                tableState.schema.value.capabilities.frozen_snapshots === true
            "
            :table="tableState"
            :open="isFrozenDiffModalOpen"
            :ui="effectiveUi"
            @close="closeFrozenDiffModal"
        />
    </section>
</template>

import type { Component, ComputedRef, MaybeRefOrGetter, Ref, ShallowRef } from 'vue'
import type {
    Cell,
    ColumnOrderState,
    ColumnPinningState,
    ColumnSizingState,
    ColumnVisibilityState,
    ExpandedState,
    Header,
    RowPinningState,
    RowSelectionState,
    VueTable,
    columnFilteringFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnResizingFeature,
    columnSizingFeature,
    columnVisibilityFeature,
    globalFilteringFeature,
    rowExpandingFeature,
    rowPaginationFeature,
    rowPinningFeature,
    rowSelectionFeature,
    rowSortingFeature,
} from '@tanstack/vue-table'
import type {
    ActionConfirmSchema,
    ActionSchema,
    BreakGlassRevealSchema,
    AttachmentCellSchemaProps,
    ColumnAlignment,
    ColumnGroupSchema,
    ColumnSchema,
    ComparisonMode,
    DatePeriod,
    EmptyStateSchema,
    FilterOption,
    FilterSchema,
    FormulaOutputFormat,
    ImportMappingProfile,
    ImportMatchMode,
    ImportTransformRule,
    IncludeSection,
    ModalActionSchema,
    PdfOrientation,
    PdfPaperSize,
    PinPosition,
    QuickCreateSchema,
    TableCommentsSchema,
    TableDensity,
    TableFormulasSchema,
    TableSchema,
    TableTabSchema,
    TableViewModeSchema,
    TransportMode,
    WrapMode,
    XlsxMultiSelectMode,
} from './schema'
import type {
    ActiveFilterChip,
    FilterValue,
    NonPaginatedTableQueryState,
    SortClause,
    TableQueryState,
    ViewOptionValue,
} from './state'
import type {
    DuplicateClusterItem,
    HygieneIssueItem,
    HygieneIssuesPagePayload,
    HygieneRuleSummaryItem,
    HygieneScanScope,
    HygieneScanStatus,
    HygieneTab,
    TableHygieneListParams,
    TableHygieneSummaryPayload,
} from './hygiene'
import type { TableHttpClient, TableTransport, WriteRequestOptions } from './transport'
import type {
    EvaluatedRowFormatting,
    FormattingEvalContext,
    ResolvedFormattingStyle,
} from '../utils/conditionalFormatting'
import type { TableHttpError } from '../transports/types'
import type {
    ActionExecutionPayload,
    ActionPartialFailureMeta,
    ActionResult,
    AttachmentItem,
    AttachmentUploadResponse,
    AiActionProposalResponse,
    AiAlertPrefill,
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiApprovalTriageResponse,
    AiBatchEditStagingResponse,
    AiBriefFormat,
    AiChartPreviewPayload,
    AiChartProposalSpec,
    AiChartResolveRequestPayload,
    AiChartResolveResponse,
    AiChartType,
    AiClarificationOption,
    AiClarificationPrompt,
    AiClarificationStateOverride,
    AiCompoundProposalResponse,
    AiCompoundSectionKey,
    AiDiagnosticActionScope,
    AiDiagnosticLookupClause,
    AiDiagnosticRemediation,
    AiDiagnosticResponse,
    AiDiagnosticSelectionPatch,
    AiExportPrefill,
    AiFormattingProposalResponse,
    AiFormulaExistingDraft,
    AiFormulaProposalResponse,
    AiImportAssistResponse,
    AiIntentRouteWire,
    AiOutlierInvestigationCard,
    AiOutlierInvestigationResponse,
    AiPromptSavePayload,
    AiPromptTemplateSchema,
    AiProposalImpactPreview,
    AiProposalOutcome,
    AiQueryIntent,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQuickCreateFieldMeta,
    AiQuickCreateMergeMode,
    AiQuickCreateMissingField,
    AiQuickCreateProposalResponse,
    AiRoutedPartialFailure,
    AiRoutedProposalResponse,
    AiRowDrillDownAction,
    AiSavedViewProposalResponse,
    AiSchedulePrefill,
    AiSummaryResponse,
    AiTokenBudgetScope,
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
    AiWorkflowPrefill,
    BatchComponentInteractionItem,
    BatchComponentInteractionResponse,
    BreakGlassQuotaStatus,
    BulkActionBatchStatus,
    BulkActionDryRunResponse,
    ChangeHistoryEntryPayload,
    ChangeHistoryEventType,
    ChangeHistoryRevertResponse,
    ChangeHistorySnapshotResponse,
    CommentItem,
    ComparisonMeta,
    ComponentInteractionError,
    ComponentInteractionResponse,
    ConditionalFormattingRule,
    CreateSnapshotResponse,
    DeleteFormulaColumnResponse,
    ExportApprovalMeta,
    ExportQuotaExceededPayload,
    FilterOptionsResponse,
    FormulaDiagnosticSchema,
    FormulaSaveSetPayload,
    FrozenSnapshotDiffResponse,
    FrozenSnapshotIntegrity,
    FrozenSnapshotListResponse,
    FrozenSnapshotStatus,
    FrozenSnapshotSummary,
    FrozenSnapshotViewPayload,
    ImportDryRunBreakdown,
    ImportPreviewResponse,
    ImportProfileSavePayload,
    ImportRepreviewPayload,
    ImportSuggestedProfile,
    MentionCandidateItem,
    MergeFieldChoicePayload,
    MergeRecordsPreviewResponse,
    OffsetPaginationMeta,
    PaginationMeta,
    PivotPayload,
    RowDetailPayload,
    RowLockInfo,
    SaveFormulaColumnResponse,
    SaveFormulaProposalInput,
    SavedViewSchema,
    SavedViewStateSchema,
    SelectionDriftConflict,
    SetOperationPayload,
    SnapshotCreateSource,
    TableChartPoint,
    TableChartSeries,
    TableDebugTelemetry,
    TableDynamicPayload,
    TableEndpoints,
    TableFxMeta,
    TableGroupItem,
    TableInitialPayload,
    TablePrefillDraftEdit,
    TableRow,
    TableSummaries,
    TableSummaryItem,
    TransientConditionalFormattingRule,
    ValidateFormulaResponse,
} from './wire'

export type ServerTableFeatures = {
    rowPaginationFeature: typeof rowPaginationFeature
    rowSortingFeature: typeof rowSortingFeature
    columnFilteringFeature: typeof columnFilteringFeature
    globalFilteringFeature: typeof globalFilteringFeature
    columnVisibilityFeature: typeof columnVisibilityFeature
    columnOrderingFeature: typeof columnOrderingFeature
    columnPinningFeature: typeof columnPinningFeature
    columnSizingFeature: typeof columnSizingFeature
    columnResizingFeature: typeof columnResizingFeature
    rowExpandingFeature: typeof rowExpandingFeature
    rowPinningFeature: typeof rowPinningFeature
    rowSelectionFeature: typeof rowSelectionFeature
    columnMeta: ServerTableColumnMeta
}

export type VueComponentLike = Component
export type AsyncComponentLoader = () => Promise<Component | { default: Component }>
export type TableComponentEntry = VueComponentLike | AsyncComponentLoader

export type TableIconName =
    | 'sortAsc'
    | 'sortDesc'
    | 'sortNeutral'
    | 'search'
    | 'clear'
    | 'filter'
    | 'chevronLeft'
    | 'chevronRight'
    | 'chevronsLeft'
    | 'chevronsRight'
    | 'alertCircle'
    | 'refresh'
    | 'check'
    | 'x'
    | 'info'
    | 'copy'
    | 'eye'
    | 'eyeOff'
    | 'pencil'
    | 'plus'
    | 'chevronDown'
    | 'trash'
    | 'inbox'
    | 'arrowDownTray'
    | 'arrowUturnLeft'
    | 'arrow-uturn-left'
    | 'moreVertical'
    | 'moreHorizontal'
    | 'columns'
    | 'lock'
    | 'printer'
    | 'upload'
    | 'sliders'
    | 'externalLink'
    | 'arrowUp'
    | 'arrowDown'
    | 'pin'
    | 'grip'
    | 'calendar'
    | 'kanban'
    | 'gantt'
    | 'list'
    | 'layoutGrid'
    | 'clock'
    | 'mapPin'
    | 'sparkles'
    | 'barChart'
    | 'command'
    | 'bell'
    | 'scale'
    | 'microphone'
    | 'stop'
    | 'archive'
    | 'shieldCheck'
    | 'messageSquare'
    | 'checkCircle'
    | 'paperclip'
    | 'fileText'
    | 'image'
    | 'film'
    | 'music'
    | 'fileArchive'
    | 'file'
    | 'gitMerge'
    | 'git-merge'
    | 'pivot'
    | 'table-2'
    | 'table'
    | 'paperAirplane'
    | 'paper-airplane'
    | 'checkBadge'
    | 'check-badge'
    | 'coins'
    | (string & {})

export type TabulaIconEntry = Component

export interface TabulaFormatterContext {
    locale: string
    timezone: string
    column?: ColumnSchema | undefined
    row?: TableRow | undefined
    format?: string | undefined
}

export interface TabulaFormatters {
    date?: ((value: string | number | Date | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    relativeDate?: ((value: string | number | Date | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    number?: ((value: number | string | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    money?:
        | ((
              amount: number | string | null | undefined,
              currency: string,
              ctx: TabulaFormatterContext & { inCents?: boolean | undefined },
          ) => string)
        | undefined
}

export type TabulaTranslator = (key: string, params?: Record<string, string | number>) => string

export interface DataTableUiClasses {
    root?: string | undefined
    toolbar?: string | undefined
    filters?: string | undefined
    filterChips?: string | undefined
    tableWrapper?: string | undefined
    table?: string | undefined
    thead?: string | undefined
    th?: string | undefined
    tbody?: string | undefined
    tr?: string | undefined
    td?: string | undefined
    pagination?: string | undefined
    empty?: string | undefined
    error?: string | undefined
    skeleton?: string | undefined
    debug?: string | undefined
    bulkBar?: string | undefined
    quickCreate?: string | undefined
    modal?: string | undefined
    undoToast?: string | undefined
    tabsBar?: string | undefined
    viewsBar?: string | undefined
    columnCustomizer?: string | undefined
    expandableRow?: string | undefined
    drawer?: string | undefined
    mobileCards?: string | undefined
    exportModal?: string | undefined
    importModal?: string | undefined
    importProfiles?: string | undefined
    importTransformEditor?: string | undefined
    tfoot?: string | undefined
    sidebar?: string | undefined
    charts?: string | undefined
    batchBar?: string | undefined
    batchDiffPanel?: string | undefined
    commandPalette?: string | undefined
    contextMenu?: string | undefined
    realtimeBanner?: string | undefined
    globalSearch?: string | undefined
    compareModal?: string | undefined
    mergeModal?: string | undefined
    scheduleModal?: string | undefined
    alertsModal?: string | undefined
    dryRunPreview?: string | undefined
    bulkPartialFailureNotice?: string | undefined
    aiBar?: string | undefined
    aiProposal?: string | undefined
    aiPinPreview?: string | undefined
    aiComparePreview?: string | undefined
    aiThread?: string | undefined
    aiDrillDownPreview?: string | undefined
    aiSummaryDrawer?: string | undefined
    aiTriagePanel?: string | undefined
    aiDiagnosticsPanel?: string | undefined
    aiVoiceToggle?: string | undefined
    aiVoiceStatus?: string | undefined
    aiPromptPopover?: string | undefined
    aiActionModal?: string | undefined
    aiFormattingPrompt?: string | undefined
    aiFormattingBanner?: string | undefined
    aiFormulaPrompt?: string | undefined
    aiFormulaModal?: string | undefined
    aiSavedViewModal?: string | undefined
    quickCreateAiPanel?: string | undefined
    quickCreateAiBanner?: string | undefined
    aiOutlierCards?: string | undefined
    aiWhatIfDrawer?: string | undefined
    aiCompoundCard?: string | undefined
    historyDrawer?: string | undefined
    historyPanel?: string | undefined
    frozenBanner?: string | undefined
    frozenModal?: string | undefined
    frozenDiffModal?: string | undefined
    breakGlassModal?: string | undefined
    commentsDrawer?: string | undefined
    commentsPopover?: string | undefined
    attachmentCell?: string | undefined
    attachmentDrawer?: string | undefined
    attachmentDropzone?: string | undefined
    comparisonControl?: string | undefined
    varianceBadge?: string | undefined
    pivotView?: string | undefined
    currencyControl?: string | undefined
    groupByControl?: string | undefined
    portalShell?: string | undefined
    findReplaceBar?: string | undefined
    hygieneDrawer?: string | undefined
    duplicateClustersPanel?: string | undefined
    hygieneBadge?: string | undefined
}

export interface MapPinItem<TCells extends Record<string, unknown> = Record<string, unknown>> {
    rowKey: string
    lat: number
    lng: number
    title: string
    row: TableRow<TCells>
}

export interface TabulaMapAdapterInstance {
    update?: ((pins: readonly MapPinItem[], selectedRowKey: string | null) => void) | undefined
    destroy: () => void
}

export interface TabulaMapAdapter {
    mount: (
        container: HTMLElement,
        context: {
            pins: readonly MapPinItem[]
            selectedRowKey: string | null
            onSelectPin: (rowKey: string) => void
        },
    ) => TabulaMapAdapterInstance
}

export interface TabulaEchoChannel {
    listen: (event: string, callback: (payload: Record<string, unknown>) => void) => TabulaEchoChannel
    stopListening?: ((event: string, callback?: (payload: Record<string, unknown>) => void) => void) | undefined
}

export interface TabulaEchoClient {
    private?: ((channel: string) => TabulaEchoChannel) | undefined
    channel?: ((channel: string) => TabulaEchoChannel) | undefined
    leave?: ((channel: string) => void) | undefined
}

export interface StageCellChangeOptions {
    interaction?: string | undefined
    payload?: Record<string, unknown> | undefined
    version?: string | null | undefined
    originalValue?: unknown
    source?: 'user' | 'ai' | undefined
    rowLabel?: string | null | undefined
    columnLabel?: string | null | undefined
    currentDisplay?: string | null | undefined
    proposedDisplay?: string | null | undefined
    requiresConfirm?: boolean | undefined
}

export interface DirtyCellChange {
    rowKey: string
    column: string
    interaction: string
    value: unknown
    originalValue: unknown
    payload: Record<string, unknown>
    version: string | null
    source?: 'user' | 'ai' | undefined
    rowLabel?: string | null | undefined
    columnLabel?: string | null | undefined
    currentDisplay?: string | null | undefined
    proposedDisplay?: string | null | undefined
    requiresConfirm?: boolean | undefined
}

export type ClipboardFormat = 'tsv' | 'markdown' | 'json'
export type ClipboardScope = 'selected' | 'page'

export interface TabulaPluginOptions {
    transport?: TableTransport | TransportMode | undefined
    httpClient?: TableHttpClient | undefined
    icons?: Partial<Record<TableIconName, TabulaIconEntry>> | undefined
    formatters?: TabulaFormatters | undefined
    components?: Record<string, TableComponentEntry> | undefined
    views?: Record<string, TableComponentEntry> | undefined
    builtInCellComponents?: Record<string, TableComponentEntry> | undefined
    builtInViewModes?: Record<string, TableComponentEntry> | undefined
    themes?: Record<string, DataTableUiClasses> | undefined
    mapAdapter?: TabulaMapAdapter | undefined
    echo?: TabulaEchoClient | undefined
    t?: TabulaTranslator | undefined
}

export interface TabulaContext {
    transport: TableTransport | TransportMode | undefined
    httpClient: TableHttpClient | undefined
    icons: Partial<Record<TableIconName, TabulaIconEntry>>
    formatters: TabulaFormatters
    components: Record<string, TableComponentEntry>
    views: Record<string, TableComponentEntry>
    themes: Record<string, DataTableUiClasses>
    mapAdapter: TabulaMapAdapter | undefined
    echo: TabulaEchoClient | undefined
    t: TabulaTranslator | undefined
}

export interface InvokeInteractionOptions {
    optimisticValue?: unknown
    skipConfirm?: boolean | undefined
}

export interface InvokeViewModeActionOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    optimisticPatch?: ((row: TableRow<TCells>) => TableRow<TCells>) | undefined
}

export interface CellComponentProps<
    TValue = unknown,
    TComponentProps extends object = Record<string, unknown>,
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    value: TValue
    row: TableRow<TCells>
    column: ColumnSchema
    componentProps: TComponentProps
    rowProps?: Record<string, unknown> | undefined
    allowedInteractions: readonly string[]
    isBusy: boolean
    error: string | null
    invoke: (
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
    validate?:
        | ((
              interaction: string,
              payload?: Record<string, unknown>,
              validateOnly?: string[],
          ) => Promise<boolean>)
        | undefined
}

export interface FrontendActionEvent<TCells extends Record<string, unknown> = Record<string, unknown>> {
    action: string
    event: string
    scope: 'row' | 'bulk' | 'table' | 'detail'
    data: Record<string, unknown>
    row?: TableRow<TCells> | undefined
    selectedRows?: TableRow<TCells>[] | undefined
    selectedKeys?: string[] | undefined
    isAllMatchingSelected?: boolean | undefined
    input?: Record<string, unknown> | undefined
    refresh: () => Promise<void>
    clearSelection: () => void
}

export type {
    EvaluatedRowFormatting,
    FormattingEvalContext,
    ResolvedFormattingStyle,
}

export interface FormattingEvaluatorAdapter<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    evaluateFormattingForRows?:
        | ((
              rows: readonly TableRow<TCells>[],
              rules: readonly ConditionalFormattingRule[],
              ctx: FormattingEvalContext,
          ) => ReadonlyMap<string, EvaluatedRowFormatting>)
        | undefined
    countRuleMatches?:
        | ((
              rows: readonly TableRow<TCells>[],
              rule: ConditionalFormattingRule,
              ctx: FormattingEvalContext,
          ) => number)
        | undefined
}

export interface UseServerTableOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
    httpClient?: TableHttpClient | undefined
    syncUrl?: boolean | undefined
    urlHistoryMode?: 'replace' | 'push' | undefined
    staleTime?: number | undefined
    prefetchNextPage?: boolean | undefined
    prefetchDetailsOnHover?: boolean | undefined
    precognition?: boolean | undefined
    flashUpdatedRows?: boolean | undefined
    cookieMirrorPreferences?: boolean | undefined
    storagePrefix?: string | undefined
    components?: Record<string, TableComponentEntry> | undefined
    views?: Record<string, TableComponentEntry> | undefined
    builtInCellComponents?: Record<string, TableComponentEntry> | undefined
    builtInViewModes?: Record<string, TableComponentEntry> | undefined
    echo?: TabulaEchoClient | undefined
    frontendActions?:
        | Record<string, (event: FrontendActionEvent<TCells>) => void | Promise<void>>
        | undefined
    onFrontendAction?: ((event: FrontendActionEvent<TCells>) => void | Promise<void>) | undefined
    onActionResult?: ((result: ActionResult) => void) | undefined
    onInteractionResult?: ((result: ComponentInteractionResponse<TCells>) => void) | undefined
    onInteractionError?: ((error: ComponentInteractionError) => void) | undefined
    onError?: ((error: Error) => void) | undefined
    initialSelectedKeys?: readonly string[] | undefined
    initialQuickCreateValues?: Record<string, unknown> | undefined
    initialDraftEdits?: readonly TablePrefillDraftEdit[] | undefined
    formattingEvaluator?: FormattingEvaluatorAdapter<TCells> | undefined
}

export interface ServerTableColumnMeta {
    schema?: ColumnSchema | undefined
    group?: ColumnGroupSchema | undefined
    align: ColumnAlignment
}

export interface TableLinkSelection<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    tableName: string
    rowKey: string
    row: TableRow<TCells>
}

export interface SaveViewInput {
    name: string
    group?: string | null | undefined
    is_shared?: boolean | undefined
    is_locked?: boolean | undefined
    is_pinned?: boolean | undefined
    is_default?: boolean | undefined
    visible_to_roles?: string[] | undefined
    shared_with_users?: Array<string | number> | undefined
    shared_with_teams?: Array<string | number> | undefined
    state?: SavedViewStateSchema | undefined
}

export interface UpdateViewInput {
    name?: string | undefined
    group?: string | null | undefined
    is_shared?: boolean | undefined
    is_locked?: boolean | undefined
    is_pinned?: boolean | undefined
    is_default?: boolean | undefined
    visible_to_roles?: string[] | undefined
    shared_with_users?: Array<string | number> | undefined
    shared_with_teams?: Array<string | number> | undefined
    state?: SavedViewStateSchema | undefined
}

export interface StartExportOptions {
    format: string
    scope: 'filtered' | 'selected' | 'page'
    columns?: string[] | undefined
    reasonCode?: string | null | undefined
    reasonNote?: string | null | undefined
    xlsxLayout?: XlsxMultiSelectMode | undefined
    xlsx_layout?: XlsxMultiSelectMode | undefined
    pdfPaper?: PdfPaperSize | undefined
    pdfOrientation?: PdfOrientation | undefined
}

export interface TableExportState {
    status:
        | 'idle'
        | 'downloading'
        | 'queued'
        | 'pending_approval'
        | 'ready'
        | 'rejected'
        | 'expired'
        | 'failed'
    exportId: string | null
    processedRows: number
    totalRows: number | null
    downloadUrl: string | null
    filename: string | null
    error: string | null
    fieldErrors?: Record<string, string[]> | undefined
    fingerprint?: string | null | undefined
    approval?: ExportApprovalMeta | null | undefined
    quotaExceeded?: ExportQuotaExceededPayload | null | undefined
}

export interface TableImportState {
    step: 'upload' | 'preview' | 'committing' | 'completed' | 'failed'
    status: 'idle' | 'uploading' | 'previewed' | 'committing' | 'queued' | 'completed' | 'failed'
    file: File | null
    preview: ImportPreviewResponse | null
    mapping: Record<string, string>
    slotMappings: Record<string, string[]>
    skipInvalidRows: boolean
    importId: string | null
    processedRows: number
    totalRows: number | null
    imported: number
    updated: number
    skipped: number
    errorReportUrl: string | null
    error: string | null
    validationErrors: Record<string, string[]>
    profiles: ImportMappingProfile[]
    loadingProfiles: boolean
    profilesLoaded: boolean
    selectedProfileId: string | null
    profileAutoMatched: boolean
    profileMatchReason: 'explicit' | 'header_fingerprint' | 'default' | null
    profileMatchScore: number | null
    suggestedProfiles: ImportSuggestedProfile[]
    transforms: Record<string, ImportTransformRule[]>
    columnDefaults: Record<string, string | number | boolean | null>
    sheetMappings: Record<string, string>
    matchMode: ImportMatchMode
    dryRun: ImportDryRunBreakdown | null
    repreviewing: boolean
    profileError: string | null
    profileWarnings: string[]
}

export type UseTableImportState = TableImportState

export interface PendingInteractionConfirm {
    rowKey: string
    column: string | null
    interaction: string
    payload: Record<string, unknown>
    options: InvokeInteractionOptions
    confirm: ActionConfirmSchema
}

export interface PendingActionDialogState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: ActionSchema
    scope: 'table' | 'row' | 'detail' | 'bulk'
    row?: TableRow<TCells> | undefined
    isBulkEdit: boolean
}

export interface ActionDryRunState {
    step: 'configure' | 'preview'
    status: 'idle' | 'loading' | 'ready' | 'error' | 'stale'
    result: BulkActionDryRunResponse | null
    error: string | null
}

export interface ManagedModalState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: ModalActionSchema
    scope: 'table' | 'row' | 'detail' | 'bulk'
    row?: TableRow<TCells> | undefined
    component: string
    presentation: 'modal' | 'slide_over'
    drawerWidth: string
    props: Record<string, unknown>
    isLoading: boolean
    error: string | null
}

export interface UndoToastItem {
    token: string
    label: string
    expiresAt: string
    expiresAtMs: number
    remainingSeconds: number
    isExecuting: boolean
    error: string | null
}

export type ActionToastTone = 'success' | 'info' | 'warning' | 'error'

export interface ActionToastItem {
    id: string
    message: string
    tone: ActionToastTone
}

export interface VirtualWindowState {
    start: number
    end: number
    total: number
}

export interface VirtualChunkStats {
    loadedChunks: number
    inflight: number
    cachedRows: number
}

export type AiQueryStatus = 'idle' | 'loading' | 'proposal' | 'applied' | 'error'

export type AiAsyncStatus = 'idle' | 'loading' | 'ready' | 'error'

export interface AiUiSnapshot {
    columnVisibility?: ColumnVisibilityState | undefined
    columnOrder?: ColumnOrderState | undefined
    columnPinning?: ColumnPinningState | undefined
    columnWidths?: ColumnSizingState | undefined
    density?: TableDensity | undefined
    wrapMode?: WrapMode | undefined
    columnWrapModes?: Record<string, WrapMode> | undefined
}

export type AiCompoundStatus = 'idle' | 'loading' | 'proposal' | 'applied' | 'error'

export interface LastAppliedAiCompound {
    proposalId: string
    included: Record<AiCompoundSectionKey, boolean>
    transientApplied: boolean
    stagedSavedView: boolean
}

export interface RowPinningUndoSnapshot<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    rowPinning: RowPinningState
    pinnedRowCache: Record<string, TableRow<TCells>>
    manuallyUnpinnedKeys: readonly string[]
}

export interface RowPinningBatchOperation<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: 'pin' | 'unpin'
    position?: 'top' | 'bottom' | undefined
    rows: readonly {
        key: string
        row?: TableRow<TCells> | null | undefined
    }[]
}

export interface CompareModalOpenOptions {
    highlightDifferencesOnly?: boolean | undefined
    focusColumns?: readonly string[] | null | undefined
    compareColumns?: readonly string[] | null | undefined
    maxRows?: number | undefined
}

export interface LastAppliedAiCompare<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    rows: readonly TableRow<TCells>[]
    options: CompareModalOpenOptions
}

export interface MergeConflictState {
    code: string
    message: string
    conflictKeys: string[]
    rows?: TableRow[] | undefined
    locks?: MergeRecordsPreviewResponse['locks'] | undefined
}

export interface MergeModalState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: ModalActionSchema
    selectedRows: readonly TableRow<TCells>[]
    preview: MergeRecordsPreviewResponse | null
    isLoadingPreview: boolean
    isCommitting: boolean
    previewError: string | null
    commitError: string | null
    fieldErrors: Record<string, string[]>
    conflictState: MergeConflictState | null
    masterKey: string | null
    fieldChoices: Record<string, MergeFieldChoicePayload>
    confirmPhrase: string
    approvalNote: string
    differencesOnly: boolean
}

export interface UseTableMergeReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    isOpen: ComputedRef<boolean>
    action: Readonly<Ref<ModalActionSchema | null>>
    selectedRows: Readonly<Ref<readonly TableRow<TCells>[]>>
    preview: Readonly<Ref<MergeRecordsPreviewResponse | null>>
    isLoadingPreview: Readonly<Ref<boolean>>
    isCommitting: Readonly<Ref<boolean>>
    previewError: Readonly<Ref<string | null>>
    commitError: Readonly<Ref<string | null>>
    fieldErrors: Readonly<Ref<Record<string, string[]>>>
    conflictState: Readonly<Ref<MergeConflictState | null>>
    masterKey: Readonly<Ref<string | null>>
    fieldChoices: Readonly<Ref<Record<string, MergeFieldChoicePayload>>>
    confirmPhrase: Ref<string>
    approvalNote: Ref<string>
    differencesOnly: Ref<boolean>
    modalState: ComputedRef<MergeModalState<TCells> | null>
    dangerConfirmPhrase: ComputedRef<string | null>
    canSubmitCommit: ComputedRef<boolean>
    open: (action: ModalActionSchema, rows: readonly TableRow<TCells>[]) => Promise<void>
    close: () => void
    selectMaster: (rowKey: string) => void
    pickFieldFromRow: (fieldKey: string, rowKey: string) => void
    useFieldStrategy: (fieldKey: string) => void
    setCustomFieldValue: (fieldKey: string, value: unknown) => void
    setConfirmPhrase: (value: string) => void
    setApprovalNote: (value: string) => void
    setDifferencesOnly: (value: boolean) => void
    refreshPreviewNow: () => Promise<MergeRecordsPreviewResponse | null>
    commitMerge: () => Promise<ActionResult | null>
}

export type AiAssistantMode =
    | 'query'
    | 'formatting'
    | 'action'
    | 'batch_edits'
    | 'formula'
    | 'quick-create'
    | 'diagnose'

export type AiActionProposalStatus =
    | 'idle'
    | 'proposing'
    | 'ready'
    | 'loading_items'
    | 'refreshing'
    | 'submitting'
    | 'error'

export interface AiActionDriftState {
    code: 'selection_drift' | 'ai_action_expired' | 'preview_stale' | 'row_locked'
    message: string
    expected_count?: number | undefined
    actual_count?: number | undefined
    drift_reason?: string | undefined
}

export type AiBatchEditStatus = 'idle' | 'loading' | 'staged' | 'error'

export type AiFormattingStatus = 'idle' | 'loading' | 'preview' | 'saving' | 'saved' | 'error'

export type AiSavedViewStatus = 'idle' | 'loading' | 'proposal' | 'saving' | 'saved' | 'error'

export interface AiSavedViewDraft {
    name: string
    group: string
    is_default: boolean
    is_pinned: boolean
    is_shared: boolean
    is_locked: boolean
    apply_after_save: boolean
}

export interface RowDrillDownFocusTarget {
    rowKey: string
    detailTab: string | null
    subTableKey: string | null
}

export interface RowDrillDownUndoSnapshot<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    expanded: ExpandedState
    activeDrawerRowKey: string | null
    focusedRowKey: string | null
    detailFocusTarget: RowDrillDownFocusTarget | null
    linkBusSelection: TableLinkSelection | null
    explicitLinkBusRow: TableRow<TCells> | null
    openedViaFallbackDrawer: boolean
}

export interface RowDrillDownExecution<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: AiRowDrillDownAction
    rowKey: string
    row: TableRow<TCells>
    presentation?: 'inline' | 'slide_over' | null | undefined
    detailTab?: string | null | undefined
    subTableKey?: string | null | undefined
}

export interface RowDrillDownExecutionResult {
    openedDetail: boolean
    openedMode: 'inline' | 'slide_over' | null
    openedViaFallbackDrawer: boolean
    publishedLinkBus: boolean
    linkedTargets: readonly string[]
}

export interface RowDrillDownAppliedSummary {
    action: AiRowDrillDownAction
    primaryLabel: string
    openedMode: 'inline' | 'slide_over' | null
    openedViaFallbackDrawer: boolean
    detailTabLabel: string | null
    subTableLabel: string | null
    linkedTargets: readonly string[]
}

export interface ComposedAiChartEntry {
    spec: AiChartProposalSpec
    preview: AiChartPreviewPayload
    isRefreshing?: boolean | undefined
}

export interface AiChartSnapshot {
    composedCharts: readonly ComposedAiChartEntry[]
    isChartsExpanded: boolean
}

export interface CreateShareableSnapshotOptions {
    copy?: boolean | undefined
    state?: Partial<TableQueryState> | undefined
    source?: SnapshotCreateSource | undefined
}

export interface AiBriefScopeChip {
    kind: 'tab' | 'search' | 'preset' | 'filter' | 'sort' | 'group_by' | 'mode' | 'date_window'
    label: string
    value: string
}

export interface AiBriefSnapshot {
    snapshotId: string
    url: string
    expiresAt: string | null
    ttlDays: number | null
    stateKey: string
}

export interface FormattedAiBrief {
    format: AiBriefFormat
    plainText: string
    html?: string | undefined
    snapshotUrl: string | null
}

export interface AiBudgetExceededInfo {
    scope: AiTokenBudgetScope | null
    resetAt: string | null
    retryAfter: number | null
    formattedResetAt: string | null
}

export interface UseTableAiOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema> | Readonly<Ref<TableSchema>>
    endpoints: ComputedRef<TableEndpoints> | Readonly<Ref<TableEndpoints>>
    schemaHash?: ComputedRef<string> | Readonly<Ref<string>> | undefined
    queryState: Readonly<Ref<TableQueryState>>
    httpClient: TableHttpClient
    transport?: TableTransport | undefined
    applyQueryState: (patch: Partial<TableQueryState>) => void
    getUiSnapshot?: (() => AiUiSnapshot) | undefined
    applyUiSnapshot?: ((snapshot: AiUiSnapshot) => void) | undefined
    getRowPinning?: (() => RowPinningState) | undefined
    captureRowPinningSnapshot?: (() => RowPinningUndoSnapshot<TCells>) | undefined
    applyRowPinningBatch?: ((operation: RowPinningBatchOperation<TCells>) => void) | undefined
    restoreRowPinningSnapshot?: ((snapshot: RowPinningUndoSnapshot<TCells>) => void) | undefined
    openCompareModal?:
        | ((
              rows?: readonly TableRow<TCells>[],
              options?: CompareModalOpenOptions,
          ) => void)
        | undefined
    applySelectionPatch?: ((patch: AiDiagnosticSelectionPatch) => void) | undefined
    getImportMapping?: (() => Record<string, string>) | undefined
    setImportMapping?: ((mapping: Record<string, string>) => void) | undefined
    getLinkedTargetTables?: (() => readonly string[]) | undefined
    captureRowDrillDownSnapshot?: (() => RowDrillDownUndoSnapshot<TCells>) | undefined
    executeRowDrillDown?:
        | ((input: RowDrillDownExecution<TCells>) => Promise<RowDrillDownExecutionResult>)
        | undefined
    restoreRowDrillDownSnapshot?: ((snapshot: RowDrillDownUndoSnapshot<TCells>) => void) | undefined
    requestActionProposalFromTriage?:
        | ((handoff: AiApprovalReviewHandoff) => Promise<void> | void)
        | undefined
    getChartSnapshot?: (() => AiChartSnapshot) | undefined
    applyChartSnapshot?: ((snapshot: AiChartSnapshot) => void) | undefined
    getSelection?:
        | (() => {
              keys: readonly string[]
              excluded_keys: readonly string[]
              select_all_matching: boolean
              cohort?: Record<string, unknown> | null | undefined
          })
        | undefined
    closeActionDialog?: (() => void) | undefined
    executeConfirmedAiAction?:
        | ((opts: {
              payload: ActionExecutionPayload
              isBulkEdit: boolean
              actionKey: string
              contextRowKey?: string | undefined
              onSuccess: () => void
              onAiConflict: (err: TableHttpError) => void
              onAiValidationError: (errors: Record<string, string[]>, rawError: TableHttpError) => void
              onUnhandledError: (err: Error) => void
          }) => Promise<boolean>)
        | undefined
    validateActionFieldWithPrecognition?:
        | ((opts: {
              fieldName: string
              isBulkEdit: boolean
              payload: ActionExecutionPayload
              currentErrors: Record<string, string[]>
              onUpdateErrors: (nextErrors: Record<string, string[]>) => void
          }) => Promise<boolean>)
        | undefined
    selectedRowKeys?: ComputedRef<readonly string[]> | Readonly<Ref<readonly string[]>> | undefined
    dirtyCells?: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>> | undefined
    stageCellChange?:
        | ((
              rowKey: string,
              columnKey: string,
              value: unknown,
              options?: StageCellChangeOptions,
          ) => void)
        | undefined
    toggleBatchEditMode?: ((enabled?: boolean) => void) | undefined
    getFormattingRules?: (() => readonly ConditionalFormattingRule[]) | undefined
    getEphemeralFormattingRules?: (() => readonly TransientConditionalFormattingRule[]) | undefined
    setEphemeralFormattingRules?:
        | ((rules: readonly ConditionalFormattingRule[] | null) => void)
        | undefined
    clearEphemeralFormattingRules?: (() => void) | undefined
    setDraftFormattingRules?:
        | ((rules: readonly ConditionalFormattingRule[] | null) => void)
        | undefined
    saveFormattingRules?:
        | ((rules: readonly ConditionalFormattingRule[]) => Promise<boolean | void>)
        | undefined
    canEditFormattingRules?: Readonly<Ref<boolean>> | undefined
    countFormattingRuleMatches?:
        | ((rule: ConditionalFormattingRule) => number | null)
        | undefined
    getFormattingMatchedRowCount?: (() => number | null) | undefined
    getFormattingRowCount?: (() => number) | undefined
    activeViewId?: Readonly<Ref<string | null>> | undefined
    saveFormulaColumn?: ((payload: FormulaSaveSetPayload) => Promise<boolean | void>) | undefined
    getActiveViewId?: (() => string | null) | undefined
    getViews?: (() => readonly SavedViewSchema[]) | undefined
    getCurrentViewState?: (() => SavedViewStateSchema) | undefined
    saveView?: ((input: SaveViewInput) => Promise<SavedViewSchema | null>) | undefined
    updateView?: ((viewId: string, input: UpdateViewInput) => Promise<SavedViewSchema | null>) | undefined
    applyView?: ((viewId: string | null) => void) | undefined
    getViewError?: (() => string | null) | undefined
    getQuickCreateValues?: (() => Record<string, unknown>) | undefined
    getQuickCreateErrors?: (() => Record<string, string[]>) | undefined
    applyQuickCreatePrefill?:
        | ((values: Record<string, unknown>, errors: Record<string, string[]>) => void)
        | undefined
    pluginTranslator?: TabulaTranslator | undefined
    createBriefSnapshot?:
        | ((state: NonPaginatedTableQueryState) => Promise<CreateSnapshotResponse | null>)
        | undefined
    auditBriefCopy?:
        | ((payload: {
              format: AiBriefFormat
              includedSnapshot: boolean
              snapshotId: string | null
          }) => void)
        | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface AiConversationTurnEntry {
    id: string
    prompt: string
    applied_explanation: string
    applied_patch: AiQueryPatch
    previous_state: TableQueryState
    applied_at: number
    response_locale?: string | null | undefined
    response_dir?: 'ltr' | 'rtl' | null | undefined
}
export interface UseTableAiReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    canQuery: ComputedRef<boolean>
    canColumnVisibility: ComputedRef<boolean>
    canColumnLayout: ComputedRef<boolean>
    canPinRows: ComputedRef<boolean>
    canCompareRows: ComputedRef<boolean>
    canRowDrillDown: ComputedRef<boolean>
    canOpenAssistant: ComputedRef<boolean>
    canChartComposer: ComputedRef<boolean>
    canSummarize: ComputedRef<boolean>
    canImportAssist: ComputedRef<boolean>
    canProposeAction: ComputedRef<boolean>
    canProposeBulkAction: ComputedRef<boolean>
    canBatchEdit: ComputedRef<boolean>
    canFormatRules: ComputedRef<boolean>
    canAuthorFormula: ComputedRef<boolean>
    assistantMode: ShallowRef<AiAssistantMode>
    setAssistantMode: (mode: AiAssistantMode) => void
    canSavedViews: ComputedRef<boolean>
    canQuickCreatePrefill: ComputedRef<boolean>
    canExportPrefill: ComputedRef<boolean>
    canSchedulePrefill: ComputedRef<boolean>
    canAlertPrefill: ComputedRef<boolean>
    canViewNavigation: ComputedRef<boolean>
    canMultiTurn: ComputedRef<boolean>
    maxTurns: ComputedRef<number>
    canMultiLanguage: ComputedRef<boolean>
    canWhatIfSimulation: ComputedRef<boolean>
    canTriageApprovals: ComputedRef<boolean>
    canDiagnose: ComputedRef<boolean>
    canRouteIntents: ComputedRef<boolean>
    linkedTargetTables: ComputedRef<readonly string[]>
    canCopyBrief: ComputedRef<boolean>
    canAttachBriefSnapshot: ComputedRef<boolean>
    canVoiceInput: ComputedRef<boolean>
    canPromptLibrary: ComputedRef<boolean>
    canSavePrompts: ComputedRef<boolean>
    canSharePrompts: ComputedRef<boolean>
    canUnitGrounding: ComputedRef<boolean>
    canValueHints: ComputedRef<boolean>
    canClarificationChips: ComputedRef<boolean>
    canImpactPreview: ComputedRef<boolean>
    canRecountFormattingImpact: ComputedRef<boolean>
    queryImpactPreview: ComputedRef<AiProposalImpactPreview | null>
    batchEditImpactPreview: ComputedRef<AiProposalImpactPreview | null>
    actionImpactPreview: ComputedRef<AiProposalImpactPreview | null>
    formattingImpactPreview: ComputedRef<AiProposalImpactPreview | null>
    formattingImpactRecount: Readonly<Ref<AiProposalImpactPreview | null>>
    impactPreviewStatus: Readonly<Ref<'idle' | 'loading' | 'ready' | 'error'>>
    recountFormattingImpact: (
        rules: readonly ConditionalFormattingRule[],
    ) => Promise<AiProposalImpactPreview | null>
    canCompoundProposals: ComputedRef<boolean>
    compoundProposal: Readonly<Ref<AiCompoundProposalResponse<TCells> | null>>
    compoundStatus: Readonly<Ref<AiCompoundStatus>>
    compoundError: Readonly<Ref<string | null>>
    compoundSectionIncluded: Readonly<Ref<Record<AiCompoundSectionKey, boolean>>>
    lastAppliedCompound: Readonly<Ref<LastAppliedAiCompound | null>>
    canUndoLastAiQuery: ComputedRef<boolean>
    queryStatus: Readonly<Ref<AiQueryStatus>>
    prompt: Readonly<Ref<string>>
    proposal: Readonly<Ref<AiQueryProposalResponse<TCells> | null>>
    pendingClarifications: ComputedRef<readonly AiClarificationPrompt[]>
    chosenClarificationOptionIds: Readonly<Ref<ReadonlySet<string>>>
    excludedChipKeys: Readonly<Ref<ReadonlySet<string>>>
    excludedPinRowKeys: Readonly<Ref<ReadonlySet<string>>>
    excludedCompareRowKeys: Readonly<Ref<ReadonlySet<string>>>
    compareDifferencesOnly: Readonly<Ref<boolean>>
    lastAppliedCompare: Readonly<Ref<LastAppliedAiCompare<TCells> | null>>
    previousStateSnapshot: Readonly<Ref<TableQueryState | null>>
    previousUiSnapshot: Readonly<Ref<AiUiSnapshot | null>>
    previousRowPinningSnapshot: Readonly<Ref<RowPinningUndoSnapshot<TCells> | null>>
    previousRowDrillDownSnapshot: Readonly<Ref<RowDrillDownUndoSnapshot<TCells> | null>>
    previousChartSnapshot: Readonly<Ref<AiChartSnapshot | null>>
    stagedChartFilters: Readonly<Ref<Record<string, FilterValue>>>
    chartPreviewStatus: Readonly<Ref<'idle' | 'loading' | 'error'>>
    chartPreviewError?: Readonly<Ref<string | null>> | undefined
    chartPreviewOverride: Readonly<Ref<AiChartResolveResponse | null>>
    lastAppliedExplanation: Readonly<Ref<string | null>>
    lastAppliedPinSummary: Readonly<
        Ref<{ action: 'pin' | 'unpin'; position: 'top' | 'bottom' | null; count: number } | null>
    >
    lastAppliedDrillDownSummary: Readonly<Ref<RowDrillDownAppliedSummary | null>>
    conversationHistory: Readonly<Ref<readonly AiConversationTurnEntry[]>>
    turnCount: ComputedRef<number>
    lastAppliedLocale: Readonly<Ref<string | null>>
    lastAppliedDir: Readonly<Ref<'ltr' | 'rtl' | null>>
    lastAppliedProposalId: Readonly<Ref<string | null>>
    queryError: Readonly<Ref<string | null>>
    queryErrorDetail: Readonly<Ref<string | null>>
    queryBudgetExceeded: Readonly<Ref<AiBudgetExceededInfo | null>>
    pendingExportPrefill: Readonly<Ref<AiExportPrefill | null>>
    pendingSchedulePrefill: Readonly<Ref<AiSchedulePrefill | null>>
    pendingAlertPrefill: Readonly<Ref<AiAlertPrefill | null>>
    summaryStatus: Readonly<Ref<AiAsyncStatus>>
    summary: Readonly<Ref<AiSummaryResponse | null>>
    summaryQueryState: Readonly<Ref<NonPaginatedTableQueryState | null>>
    summaryError: Readonly<Ref<string | null>>
    summaryErrorDetail: Readonly<Ref<string | null>>
    briefSnapshot: Readonly<Ref<AiBriefSnapshot | null>>
    briefSnapshotStatus: Readonly<Ref<'idle' | 'creating' | 'ready' | 'error'>>
    briefSnapshotError: Readonly<Ref<string | null>>
    summaryBudgetExceeded: Readonly<Ref<AiBudgetExceededInfo | null>>
    importAssistStatus: Readonly<Ref<AiAsyncStatus>>
    importAssist: Readonly<Ref<AiImportAssistResponse | null>>
    importAssistError: Readonly<Ref<string | null>>
    importAssistErrorDetail: Readonly<Ref<string | null>>
    actionProposalStatus: Readonly<Ref<AiActionProposalStatus>>
    actionProposal: Readonly<Ref<AiActionProposalResponse | null>>
    actionProposalError: Readonly<Ref<string | null>>
    actionInputValues: Ref<Record<string, unknown>>
    actionCheckedFields: Ref<Record<string, boolean>>
    actionInputErrors: Readonly<Ref<Record<string, string[]>>>
    actionDeselectedKeys: Readonly<Ref<ReadonlySet<string>>>
    actionSelectedRowKey: Ref<string | null>
    actionItemsSearch: Readonly<Ref<string>>
    actionItemsPerPage: Readonly<Ref<number>>
    actionDrift: Readonly<Ref<AiActionDriftState | null>>
    actionDangerAcknowledged: Ref<boolean>
    actionDangerPhraseInput: Ref<string>
    actionSelectedCount: ComputedRef<number>
    canConfirmAiAction: ComputedRef<boolean>
    batchEditStatus: Readonly<Ref<AiBatchEditStatus>>
    batchEditPrompt: Readonly<Ref<string>>
    batchEditResult: Readonly<Ref<AiBatchEditStagingResponse | null>>
    batchEditError: Readonly<Ref<string | null>>
    batchEditErrorDetail: Readonly<Ref<string | null>>
    batchEditPreservedManualCount: Readonly<Ref<number>>
    formattingStatus: Readonly<Ref<AiFormattingStatus>>
    formattingPrompt: Readonly<Ref<string>>
    formattingProposal: Readonly<Ref<AiFormattingProposalResponse | null>>
    excludedFormattingRuleIds: Readonly<Ref<ReadonlySet<string>>>
    formattingPreviewRules: ComputedRef<readonly ConditionalFormattingRule[]>
    previousFormattingRulesSnapshot: Readonly<Ref<readonly ConditionalFormattingRule[] | null>>
    lastSavedFormattingProposalId: Readonly<Ref<string | null>>
    lastFormattingExplanation: Readonly<Ref<string | null>>
    formattingError: Readonly<Ref<string | null>>
    formattingErrorDetail: Readonly<Ref<string | null>>
    formulaStatus: Readonly<Ref<AiAsyncStatus>>
    formulaProposal: Readonly<Ref<AiFormulaProposalResponse | null>>
    formulaError: Readonly<Ref<string | null>>
    formulaErrorDetail: Readonly<Ref<string | null>>
    savedViewStatus: Readonly<Ref<AiSavedViewStatus>>
    savedViewPrompt: Readonly<Ref<string>>
    savedViewProposal: Readonly<Ref<AiSavedViewProposalResponse | null>>
    savedViewDraft: Readonly<Ref<AiSavedViewDraft | null>>
    excludedSavedViewChipKeys: Readonly<Ref<ReadonlySet<string>>>
    savedViewError: Readonly<Ref<string | null>>
    savedViewErrorDetail: Readonly<Ref<string | null>>
    lastSavedView: Readonly<Ref<SavedViewSchema | null>>
    quickCreateStatus: Readonly<Ref<AiAsyncStatus>>
    quickCreateSnippet: Readonly<Ref<string>>
    quickCreateProposal: Readonly<Ref<AiQuickCreateProposalResponse | null>>
    quickCreateFilledFields: Readonly<Ref<Readonly<Record<string, AiQuickCreateFieldMeta>>>>
    quickCreateMissingFields: ComputedRef<readonly AiQuickCreateMissingField[]>
    quickCreateError: Readonly<Ref<string | null>>
    quickCreateErrorDetail: Readonly<Ref<string | null>>
    canUndoQuickCreatePrefill: ComputedRef<boolean>
    canInvestigateOutliers: ComputedRef<boolean>
    outlierStatus: Readonly<Ref<AiAsyncStatus>>
    outlierInvestigation: Readonly<Ref<AiOutlierInvestigationResponse | null>>
    outlierError: Readonly<Ref<string | null>>
    outlierErrorDetail: Readonly<Ref<string | null>>
    activeOutlierCardId: Readonly<Ref<string | null>>
    whatIfStatus: Readonly<Ref<AiAsyncStatus>>
    whatIfPrompt: Readonly<Ref<string>>
    whatIfResult: Readonly<Ref<AiWhatIfSimulationResponse | null>>
    whatIfError: Readonly<Ref<string | null>>
    whatIfErrorDetail: Readonly<Ref<string | null>>
    triageStatus: Readonly<Ref<AiAsyncStatus>>
    triage: Readonly<Ref<AiApprovalTriageResponse | null>>
    triageError: Readonly<Ref<string | null>>
    triageErrorDetail: Readonly<Ref<string | null>>
    lastAppliedTriageChipId: Readonly<Ref<string | null>>
    triageHandoffNotice: Readonly<Ref<string | null>>
    diagnosticStatus: Readonly<Ref<AiAsyncStatus>>
    diagnosticResult: Readonly<Ref<AiDiagnosticResponse | null>>
    diagnosticError: Readonly<Ref<string | null>>
    diagnosticErrorDetail: Readonly<Ref<string | null>>
    importAssistBudgetExceeded: Readonly<Ref<AiBudgetExceededInfo | null>>
    promptLibraryStatus: Readonly<Ref<AiAsyncStatus>>
    promptTemplates: Readonly<Ref<readonly AiPromptTemplateSchema[]>>
    promptLibraryError: Readonly<Ref<string | null>>
    promptOwnedCount: Readonly<Ref<number>>
    activePromptTemplateId: Readonly<Ref<string | null>>
    intentRoute: Readonly<Ref<AiIntentRouteWire | null>>
    intentRouteStatus: Readonly<Ref<AiAsyncStatus>>
    intentRouteError: Readonly<Ref<string | null>>
    intentRoutePartialFailures: Readonly<Ref<readonly AiRoutedPartialFailure[]>>
    setPrompt: (value: string) => void
    submitAiQuery: (
        prompt: string,
        options?: {
            mergeMode?: 'merge' | 'replace' | undefined
            intent?: AiQueryIntent | undefined
            responseLocale?: string | null | undefined
            /** Clarification-chip resolution: replaces the submitted state after sanitization. */
            stateOverride?: AiClarificationStateOverride | undefined
        },
    ) => Promise<AiQueryProposalResponse<TCells> | null>
    resolveClarification: (
        option: AiClarificationOption,
        promptQuestion?: string,
    ) => Promise<AiQueryProposalResponse<TCells> | null>
    submitAiRoutedPrompt: (
        prompt: string,
        options?: {
            mergeMode?: 'merge' | 'replace' | undefined
        },
    ) => Promise<AiRoutedProposalResponse<TCells> | null>
    toggleProposalChip: (chipKey: string) => void
    toggleProposalPinRow: (rowKey: string) => void
    setAllProposalPinRows: (included: boolean) => void
    toggleProposalCompareRow: (rowKey: string) => void
    setCompareDifferencesOnly: (value: boolean) => void
    reopenLastAiComparison: () => void
    applyAiProposal: () => Promise<void>
    applyAiProposalAndStagePrefill: () => AiWorkflowPrefill | null
    clearPendingPrefill: (kind?: 'export' | 'schedule' | 'alert') => void
    discardAiProposal: () => void
    undoLastAiQuery: () => void
    stepBackToTurn: (turnIndex: number) => void
    resetConversation: (options?: { restoreInitialState?: boolean | undefined }) => void
    updateProposedChartSpec: (
        patch: Partial<AiChartResolveRequestPayload['spec']>,
        filterOverride?: Record<string, FilterValue>,
    ) => Promise<AiChartResolveResponse | null>
    resolveChartForState: (
        spec: AiChartProposalSpec,
        state: Partial<TableQueryState>,
    ) => Promise<AiChartResolveResponse | null>
    requestAiSummary: (
        focusPrompt?: string,
        options?: { responseLocale?: string | null | undefined },
    ) => Promise<AiSummaryResponse | null>
    clearAiSummary: () => void
    ensureBriefSnapshot: () => Promise<AiBriefSnapshot | null>
    clearBriefSnapshot: () => void
    recordBriefCopy: (format: AiBriefFormat, snapshot: AiBriefSnapshot | null) => void
    requestAiImportAssist: (importToken: string) => Promise<AiImportAssistResponse | null>
    applyAiImportSuggestions: (minConfidence?: number) => Record<string, string>
    proposeAiAction: (
        prompt: string,
        opts?: { contextRowKey?: string | null; includeSelection?: boolean },
    ) => Promise<AiActionProposalResponse | null>
    fetchAiActionItemsPage: (
        page: number,
        opts?: { search?: string; perPage?: number },
    ) => Promise<void>
    refreshAiActionProposal: () => Promise<void>
    toggleAiActionRow: (rowKey: string) => void
    toggleAiActionPageSelection: (selectAllOnPage: boolean) => void
    resetAiActionDeselections: () => void
    selectAiActionSingleRow: (rowKey: string) => void
    validateAiActionField: (fieldName: string) => Promise<void>
    confirmAiAction: () => Promise<void>
    dismissAiActionProposal: () => void
    setBatchEditPrompt: (value: string) => void
    requestAiBatchEdits: (
        prompt: string,
        options?: { useSelection?: boolean | undefined; overwriteManual?: boolean | undefined },
    ) => Promise<AiBatchEditStagingResponse | null>
    applyBatchEditTargetFilter: () => void
    clearAiBatchEdit: () => void
    setFormattingPrompt: (value: string) => void
    submitAiFormatting: (
        prompt: string,
        options?: { mergeMode?: 'merge' | 'replace' | undefined },
    ) => Promise<AiFormattingProposalResponse | null>
    toggleProposedFormattingRule: (ruleId: string) => void
    saveAiFormattingProposal: () => Promise<boolean>
    discardAiFormattingProposal: () => void
    undoLastAiFormatting: () => Promise<boolean>
    resetFormattingState: () => void
    authorFormula: (
        prompt: string,
        options?: { existingFormula?: AiFormulaExistingDraft | null | undefined },
    ) => Promise<AiFormulaProposalResponse | null>
    clearFormulaProposal: () => void
    saveFormulaProposal: (payload: SaveFormulaProposalInput) => Promise<boolean>
    setSavedViewPrompt: (value: string) => void
    submitAiSavedView: (prompt: string) => Promise<AiSavedViewProposalResponse | null>
    updateSavedViewDraft: (patch: Partial<AiSavedViewDraft>) => void
    toggleSavedViewProposalChip: (chipKey: string) => void
    confirmAiSavedView: () => Promise<SavedViewSchema | null>
    discardAiSavedViewProposal: () => void
    setQuickCreateSnippet: (value: string) => void
    submitAiQuickCreate: (
        snippet: string,
        options?: { mergeMode?: AiQuickCreateMergeMode | undefined },
    ) => Promise<AiQuickCreateProposalResponse | null>
    clearQuickCreateFieldHighlight: (fieldName: string) => void
    undoQuickCreatePrefill: () => void
    dismissQuickCreatePrefill: () => void
    requestOutlierInvestigation: (
        prompt?: string | null,
    ) => Promise<AiOutlierInvestigationResponse | null>
    applyOutlierCard: (card: AiOutlierInvestigationCard) => void
    clearOutlierInvestigation: () => void
    setWhatIfPrompt: (value: string) => void
    submitWhatIfSimulation: (prompt?: string) => Promise<AiWhatIfSimulationResponse | null>
    recalculateWhatIfSimulation: (
        override: AiWhatIfSpecOverride,
    ) => Promise<AiWhatIfSimulationResponse | null>
    applyWhatIfScopeToView: () => boolean
    clearWhatIfSimulation: () => void
    requestApprovalTriage: (
        prompt?: string | null,
        options?: { forceRefresh?: boolean | undefined },
    ) => Promise<AiApprovalTriageResponse | null>
    applyApprovalTriageChip: (chip: AiApprovalFilterChip) => void
    handoffApprovalTriageToBulkReview: (handoff: AiApprovalReviewHandoff) => Promise<void>
    clearApprovalTriage: () => void
    diagnoseMissingRecord: (
        promptOrLookup: string | AiDiagnosticLookupClause[],
    ) => Promise<AiDiagnosticResponse | null>
    diagnoseActionEligibility: (params: {
        rowKeys: string[]
        actionKey?: string | null | undefined
        actionScope?: AiDiagnosticActionScope | null | undefined
        prompt?: string | null | undefined
        selectAllMatching?: boolean | undefined
    }) => Promise<AiDiagnosticResponse | null>
    diagnosePrompt: (
        prompt: string,
        selectedRowKeys?: string[],
    ) => Promise<AiDiagnosticResponse | null>
    applyDiagnosticRemediation: (remediation: AiDiagnosticRemediation) => void
    clearDiagnostics: () => void
    loadPromptLibrary: (force?: boolean) => Promise<readonly AiPromptTemplateSchema[]>
    selectPromptTemplate: (templateId: string | null) => void
    runPromptTemplate: (
        template: AiPromptTemplateSchema,
        params: Record<string, string | number | null>,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ) => Promise<AiQueryProposalResponse<TCells> | AiSummaryResponse | null>
    savePromptTemplate: (payload: AiPromptSavePayload) => Promise<AiPromptTemplateSchema | null>
    updatePromptTemplate: (
        templateId: string,
        payload: Partial<AiPromptSavePayload>,
    ) => Promise<AiPromptTemplateSchema | null>
    deletePromptTemplate: (templateId: string) => Promise<boolean>
    sendAiFeedback: (proposalId: string | null | undefined, outcome: AiProposalOutcome) => void
    submitAiCompound: (
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            formattingMergeMode?: 'merge' | 'replace' | undefined
            sections?: AiCompoundSectionKey[] | undefined
            responseLocale?: string | null | undefined
        },
    ) => Promise<AiCompoundProposalResponse<TCells> | null>
    toggleCompoundSection: (section: AiCompoundSectionKey) => void
    applyAiCompoundProposal: () => Promise<void>
    discardAiCompoundProposal: () => void
    saveCompoundFormattingSection: () => Promise<boolean>
    stageCompoundSavedViewSection: (section: AiSavedViewProposalResponse) => boolean
    promoteTransientFormattingRules: (
        rulesToPromote?: readonly ConditionalFormattingRule[],
    ) => Promise<boolean>
    cancelAiRequests: () => void
}

export interface ChangeHistoryFilterState {
    column: string | null
    actorId: string | null
    event: string | null
    from: string | null
    to: string | null
}

export interface UseChangeHistoryReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    isEnabled: ComputedRef<boolean>
    activeRowKey: Readonly<Ref<string | null>>
    entries: Readonly<Ref<readonly ChangeHistoryEntryPayload[]>>
    heading: Readonly<Ref<string | null>>
    rowVersion: Readonly<Ref<string | null>>
    isLoading: Readonly<Ref<boolean>>
    isLoadingMore: Readonly<Ref<boolean>>
    isReverting: Readonly<Ref<boolean>>
    error: Readonly<Ref<string | null>>
    hasMore: Readonly<Ref<boolean>>
    filters: Readonly<Ref<ChangeHistoryFilterState>>
    availableActors: Readonly<Ref<readonly { id: string; label: string }[]>>
    availableEvents: Readonly<Ref<readonly ChangeHistoryEventType[]>>
    canRevertField: ComputedRef<boolean>
    canRestoreVersion: ComputedRef<boolean>
    activeSnapshot: Readonly<Ref<ChangeHistorySnapshotResponse | null>>
    isLoadingSnapshot: Readonly<Ref<boolean>>
    snapshotError: Readonly<Ref<string | null>>
    conflictMessage: Readonly<Ref<string | null>>
    lockedBy: Readonly<Ref<RowLockInfo | null>>
    revertError: Readonly<Ref<string | null>>
    revertFieldErrors: Readonly<Ref<Record<string, string[]>>>
    statusAnnouncement: Readonly<Ref<string>>
    openDrawer: (rowKey: string) => Promise<void>
    closeDrawer: () => void
    loadForRow: (rowKey: string, resetFilters?: boolean) => Promise<void>
    loadMore: () => Promise<void>
    setFilter: (patch: Partial<ChangeHistoryFilterState>) => Promise<void>
    resetFilters: () => Promise<void>
    loadPointInTimeDiff: (entryId: string, compareEntryId?: string | null) => Promise<void>
    clearPointInTimeDiff: () => void
    clearRevertFeedback: () => void
    revertField: (input: {
        entryId: string
        field: string
        target?: 'before' | 'after'
        reason?: string | null
        ticketId?: string | null
    }) => Promise<ChangeHistoryRevertResponse<TCells>>
    restoreSnapshot: (input: {
        entryId: string
        fields?: string[]
        reason?: string | null
        ticketId?: string | null
    }) => Promise<ChangeHistoryRevertResponse<TCells>>
}

export type CommentsStatusFilter = 'all' | 'unresolved' | 'resolved'

export interface CommentPopoverAnchorRect {
    top: number
    left: number
    width: number
    height: number
}

export interface ActiveCommentPopoverState {
    rowKey: string
    columnKey: string
    anchorRect: CommentPopoverAnchorRect
}

export interface CreateCommentInput {
    rowKey: string
    columnKey?: string | null | undefined
    parentId?: string | null | undefined
    body: string
    mentionIds?: readonly string[] | undefined
}

export interface UseTableCommentsReturn {
    isEnabled: ComputedRef<boolean>
    config: ComputedRef<TableCommentsSchema | null>
    activeDrawerRowKey: Readonly<Ref<string | null>>
    activeColumnFilter: Readonly<Ref<string | null>>
    activeStatusFilter: Readonly<Ref<CommentsStatusFilter>>
    activePopover: Readonly<Ref<ActiveCommentPopoverState | null>>
    threads: Readonly<Ref<readonly CommentItem[]>>
    nextCursor: Readonly<Ref<string | null>>
    hasMore: Readonly<Ref<boolean>>
    isLoading: Readonly<Ref<boolean>>
    isLoadingMore: Readonly<Ref<boolean>>
    isSubmitting: Readonly<Ref<boolean>>
    error: Readonly<Ref<string | null>>
    fieldErrors: Readonly<Ref<Record<string, string[]>>>
    openRowComments: (rowKey: string, columnKey?: string | null) => Promise<void>
    openCellPopover: (
        rowKey: string,
        columnKey: string,
        anchorEl: HTMLElement | CommentPopoverAnchorRect,
    ) => Promise<void>
    promotePopoverToDrawer: (columnKey?: string | null) => Promise<void>
    setColumnFilter: (columnKey: string | null) => Promise<void>
    setStatusFilter: (status: CommentsStatusFilter) => Promise<void>
    loadMore: () => Promise<void>
    refresh: () => Promise<void>
    closeComments: () => void
    createComment: (input: CreateCommentInput) => Promise<CommentItem | null>
    updateComment: (
        rowKey: string,
        commentId: string,
        body: string,
        mentionIds?: readonly string[],
    ) => Promise<CommentItem | null>
    deleteComment: (rowKey: string, commentId: string) => Promise<boolean>
    resolveThread: (rowKey: string, commentId: string) => Promise<CommentItem | null>
    reopenThread: (rowKey: string, commentId: string) => Promise<CommentItem | null>
    markRowRead: (rowKey: string) => Promise<void>
    searchMentionCandidates: (
        rowKey: string,
        query: string,
        signal?: AbortSignal,
    ) => Promise<readonly MentionCandidateItem[]>
    clearError: () => void
}

export interface UseServerTableReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    table: VueTable<ServerTableFeatures, TableRow<TCells>>
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    mutateSet: <TResponse = unknown>(
        payload: SetOperationPayload,
        options?: WriteRequestOptions,
    ) => Promise<TResponse>
    dynamic: ComputedRef<TableDynamicPayload>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    isPrefilledRows: ComputedRef<boolean>
    meta: ComputedRef<PaginationMeta>
    queryState: Readonly<Ref<TableQueryState>>
    searchInput: Readonly<Ref<string>>
    isFetching: ComputedRef<boolean>
    isPlaceholderData: ComputedRef<boolean>
    isError: ComputedRef<boolean>
    error: ComputedRef<Error | null>
    hasActiveFilters: ComputedRef<boolean>
    activeFilterChips: ComputedRef<ActiveFilterChip[]>
    summaries: ComputedRef<TableSummaries>
    debug: ComputedRef<TableDebugTelemetry | null>
    transportMode: ComputedRef<TransportMode | (string & {})>
    density: Ref<TableDensity>
    wrapMode: Ref<WrapMode>
    columnWrapModes?: Ref<Record<string, WrapMode>> | undefined
    columnVisibility: Ref<ColumnVisibilityState>
    columnOrder: Ref<ColumnOrderState>
    columnPinning: Ref<ColumnPinningState>
    columnSizing: Ref<ColumnSizingState>
    expanded: Ref<ExpandedState>
    rowPinning: Ref<RowPinningState>
    rowSelection: Ref<RowSelectionState>
    retry: () => Promise<void>
    setSearch: (value: string) => void
    setTab: (tabKey: string | null) => void
    setFilter: (key: string, value: FilterValue) => void
    clearFilter: (key: string) => void
    clearAllFilters: () => void
    resetAll: () => void
    toggleSort: (columnKey: string, multi?: boolean) => void
    setPage: (page: number) => void
    setCursor: (cursor: string | null) => void
    nextPage: () => void
    previousPage: () => void
    firstPage: () => void
    lastPage: () => void
    setPerPage: (size: number) => void
    prefetchNextPage: () => void
    setColumnVisible: (key: string, visible: boolean) => void
    reorderColumns: (keys: string[]) => void
    moveColumn: (sourceKey: string, targetKey: string) => void
    pinColumn: (key: string, position: PinPosition | false) => void
    setDensity: (nextDensity: TableDensity) => void
    setWrapMode: (nextMode: WrapMode) => void
    setColumnWrapMode?: ((key: string, mode: WrapMode | null) => void) | undefined
    autoFitColumn: (columnKey: string, widthPx?: number) => void
    savePreferences: () => Promise<void>
    resetPreferences: () => Promise<void>
    formattingRules: ComputedRef<readonly ConditionalFormattingRule[]>
    draftFormattingRules: Readonly<Ref<readonly ConditionalFormattingRule[] | null>>
    ephemeralFormattingRules: Readonly<Ref<readonly TransientConditionalFormattingRule[]>>
    effectiveFormattingRules: ComputedRef<readonly ConditionalFormattingRule[]>
    evaluatedFormatting: ComputedRef<ReadonlyMap<string, EvaluatedRowFormatting>>
    canEditFormattingRules: ComputedRef<boolean>
    isSavingFormatting: Readonly<Ref<boolean>>
    formattingError: Readonly<Ref<string | null>>
    setDraftFormattingRules: (rules: readonly ConditionalFormattingRule[] | null) => void
    setEphemeralFormattingRules: (rules: readonly ConditionalFormattingRule[] | null) => void
    clearEphemeralFormattingRules: () => void
    saveFormattingRules: (rules: readonly ConditionalFormattingRule[]) => Promise<boolean>
    preloadFormattingEvaluator: () => Promise<void>
    countFormattingRuleMatches: (rule: ConditionalFormattingRule) => number | null
    views: ComputedRef<readonly SavedViewSchema[]>
    activeViewId: Readonly<Ref<string | null>>
    isSavingView: ComputedRef<boolean>
    viewError: Readonly<Ref<string | null>>
    applyView: (viewId: string | null) => void
    saveView: (input: SaveViewInput) => Promise<SavedViewSchema | null>
    updateView: (viewId: string, input: UpdateViewInput) => Promise<SavedViewSchema | null>
    deleteView: (viewId: string) => Promise<boolean>
    duplicateView: (viewId: string, name?: string) => Promise<SavedViewSchema | null>
    createShareableSnapshot: (
        options?: CreateShareableSnapshotOptions,
    ) => Promise<CreateSnapshotResponse | null>
    applyColumnSet: (setKey: string) => void
    linkedSourceState: ComputedRef<TableLinkSelection | null>
    isLinkedEmpty: ComputedRef<boolean>
    exportState: Readonly<Ref<TableExportState>>
    startExport: (options: StartExportOptions) => Promise<void>
    cancelExportPolling: () => void
    resetExport: () => void
    downloadReadyExport: () => void
    checkExportStatus: () => Promise<void>
    importState: Readonly<Ref<TableImportState>>
    downloadImportTemplate: (format?: 'csv' | 'xlsx') => Promise<void>
    uploadImportPreview: (
        file: File,
        mapping?: Record<string, string>,
        slotMappings?: Record<string, string[]>,
        extra?: {
            profile_id?: string | null | undefined
            match_mode?: ImportMatchMode | undefined
            transforms?: Record<string, ImportTransformRule[]> | undefined
            column_defaults?: Record<string, string | number | boolean | null> | undefined
            sheet_mappings?: Record<string, string> | undefined
        },
    ) => Promise<ImportPreviewResponse | null>
    repreviewImport: (
        overrides?: Partial<Omit<ImportRepreviewPayload, 'import_token'>>,
    ) => Promise<ImportPreviewResponse | null>
    loadImportProfiles: (force?: boolean) => Promise<readonly ImportMappingProfile[]>
    applyImportProfile: (profileId: string | null) => Promise<ImportPreviewResponse | null>
    clearImportProfile: (options?: {
        keepDraft?: boolean | undefined
    }) => Promise<ImportPreviewResponse | null>
    setImportMapping: (mapping: Record<string, string>) => void
    setImportSlotMappings: (slotMappings: Record<string, string[]>) => void
    setImportTransforms: (transforms: Record<string, ImportTransformRule[]>) => void
    setImportColumnDefaults: (
        columnDefaults: Record<string, string | number | boolean | null>,
    ) => void
    setImportSheetMappings: (sheetMappings: Record<string, string>) => void
    setImportMatchMode: (matchMode: ImportMatchMode) => void
    saveImportProfile: (
        payload: ImportProfileSavePayload,
    ) => Promise<ImportMappingProfile | null>
    updateImportProfile: (
        profileId: string,
        payload: Partial<ImportProfileSavePayload>,
    ) => Promise<ImportMappingProfile | null>
    deleteImportProfile: (profileId: string) => Promise<boolean>
    downloadImportErrorReport: () => void
    commitImport: (skipInvalidRows?: boolean) => Promise<void>
    cancelImportPolling: () => void
    resetImport: () => void
    expandedRowKeys: ComputedRef<readonly string[]>
    rowDetailsCache: Readonly<Ref<Record<string, RowDetailPayload>>>
    loadingDetailKeys: Readonly<Ref<ReadonlySet<string>>>
    detailErrors: Readonly<Ref<Record<string, string>>>
    activeDrawerRowKey: Readonly<Ref<string | null>>
    toggleRowExpanded: (rowKey: string) => Promise<void>
    collapseAll: () => void
    openRowDrawer: (rowKey: string) => Promise<void>
    closeRowDrawer: () => void
    navigateDrawer: (direction: 'prev' | 'next') => Promise<void>
    prefetchRowDetails: (rowKey: string) => void
    retryRowDetails: (rowKey: string) => Promise<void>
    activeTab: ComputedRef<string | null>
    fetchFilterOptions: (
        filterKey: string,
        params?: { q?: string | undefined; page?: number | undefined },
    ) => Promise<FilterOptionsResponse>
    filterOptionsCache: Readonly<Ref<Record<string, readonly FilterOption[]>>>
    loadingFilterOptions: Readonly<Ref<ReadonlySet<string>>>
    filterOptionsHasMore: Readonly<Ref<Record<string, boolean>>>
    filterOptionsError: Readonly<Ref<Record<string, string>>>
    loadMore: () => Promise<void>
    hasMore: ComputedRef<boolean>
    canLoadMore: ComputedRef<boolean>
    isLoadingMore: ComputedRef<boolean>
    isPollingPaused: ComputedRef<boolean>
    pausePolling: () => void
    resumePolling: () => void
    registerActiveOverlay: (id: string, isOpen: boolean) => void
    recentlyUpdatedKeys: Readonly<Ref<ReadonlySet<string>>>
    recentlyAddedKeys: Readonly<Ref<ReadonlySet<string>>>
    focusedRowKey: Readonly<Ref<string | null>>
    setFocusedRow: (rowKey: string | null) => void
    handleTableKeydown: (event: KeyboardEvent, options?: { focusSearch?: () => void }) => void
    resolveCellComponent: (column: ColumnSchema) => Component | null
    invokeCellInteraction: (
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
    invokeViewModeAction: (
        mode: string,
        rowKey: string,
        action: string,
        payload?: Record<string, unknown>,
        options?: InvokeViewModeActionOptions<TCells>,
    ) => Promise<ComponentInteractionResponse<TCells>>
    validateCellInteraction: (
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload?: Record<string, unknown>,
        validateOnly?: string[],
    ) => Promise<boolean>
    invokeBatchCellInteractions: (
        changes: BatchComponentInteractionItem[],
    ) => Promise<{ ok: boolean; updated_rows: TableRow<TCells>[]; count: number }>
    busyCells: Readonly<Ref<ReadonlySet<string>>>
    cellErrors: Readonly<Ref<Record<string, string>>>
    clearCellError: (rowKey: string, colKey: string | null) => void
    pendingInteractionConfirm: Readonly<Ref<PendingInteractionConfirm | null>>
    confirmPendingInteraction: () => Promise<void>
    cancelPendingInteraction: () => void
    selectedKeys: ComputedRef<string[]>
    selectedCount: ComputedRef<number>
    selectedRowsOnPage: ComputedRef<readonly TableRow<TCells>[]>
    selectAllMatching: Readonly<Ref<boolean>>
    excludedKeys: ComputedRef<string[]>
    activeSelectionCohort: ComputedRef<Record<string, unknown> | null>
    selectedTotals: ComputedRef<TableSummaries>
    isLoadingSelectionSummary: ComputedRef<boolean>
    isRowSelected: (row: TableRow<TCells>) => boolean
    isRowSelectable: (row: TableRow<TCells>) => boolean
    getRowDisabledReason: (row: TableRow<TCells>) => string | null
    toggleRowSelection: (row: TableRow<TCells>, checked?: boolean) => void
    isAllOnPageSelected: ComputedRef<boolean>
    isSomeOnPageSelected: ComputedRef<boolean>
    toggleSelectAllOnPage: (checked?: boolean) => void
    enableSelectAllMatching: () => void
    clearSelection: () => void
    canRunBulkAction: (action: ActionSchema) => boolean
    getBulkActionDisabledReason: (action: ActionSchema) => string | null
    triggerAction: (
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
    ) => Promise<void>
    pendingActionDialog: Readonly<Ref<PendingActionDialogState<TCells> | null>>
    actionModalValues: Ref<Record<string, unknown>>
    actionModalCheckedFields: Ref<Record<string, boolean>>
    actionModalErrors: Readonly<Ref<Record<string, string[]>>>
    isSubmittingAction: ComputedRef<boolean>
    isLoadingActionProps: ComputedRef<boolean>
    selectionDrift: Readonly<Ref<SelectionDriftConflict | null>>
    actionDryRun: Readonly<Ref<ActionDryRunState | null>>
    requestActionDryRun: () => Promise<BulkActionDryRunResponse | null>
    editActionDryRunInputs: () => void
    submitActionDialog: (acceptDrift?: boolean) => Promise<void>
    validateActionField: (fieldName: string) => Promise<boolean>
    closeActionDialog: () => void
    managedModal: Readonly<Ref<ManagedModalState<TCells> | null>>
    closeManagedModal: () => void
    bulkActionBatch: Readonly<Ref<BulkActionBatchStatus | null>>
    dismissBulkActionBatch: () => void
    lastBulkPartialFailures: Readonly<Ref<ActionPartialFailureMeta | null>>
    dismissBulkPartialFailures: () => void
    undoToasts: Readonly<Ref<readonly UndoToastItem[]>>
    executeUndo: (token: string) => Promise<void>
    dismissUndo: (token: string) => void
    actionToasts: Readonly<Ref<readonly ActionToastItem[]>>
    dismissActionToast: (id: string) => void
    quickCreateValues: Ref<Record<string, unknown>>
    quickCreateErrors: Readonly<Ref<Record<string, string[]>>>
    isCreatingRow: ComputedRef<boolean>
    validateQuickCreateField: (fieldName: string) => Promise<boolean>
    submitQuickCreate: () => Promise<boolean>
    resetQuickCreate: (options?: { restorePrefill?: boolean | undefined }) => void
    activeViewMode: ComputedRef<TableViewModeSchema | null>
    viewMode: ComputedRef<string>
    setViewMode: (key: string) => void
    setViewOptions: (options: Record<string, ViewOptionValue> | undefined) => void
    resolveViewModeComponent: (modeKey?: string) => Component | null
    groupBy: ComputedRef<string | null>
    groupByLevels: ComputedRef<readonly string[]>
    setGroupBy: (key: string | readonly string[] | null) => void
    addGroupByLevel: (key: string) => void
    removeGroupByLevel: (key: string) => void
    reorderGroupByLevels: (levels: readonly string[]) => void
    groups: ComputedRef<readonly TableGroupItem[]>
    pivot: ComputedRef<PivotPayload | null>
    drillThroughPivotCell: (
        payload: PivotDrillThroughPayload | Record<string, FilterValue | undefined>,
    ) => void
    charts: ComputedRef<Record<string, TableChartSeries>>
    composedCharts: Readonly<Ref<readonly ComposedAiChartEntry[]>>
    isChartsExpanded: Readonly<Ref<boolean>>
    toggleCharts: (expanded?: boolean) => Promise<void>
    removeComposedChart: (key: string) => void
    updateComposedChartType: (key: string, nextType: AiChartType | 'pie') => Promise<void>
    toggleChartCrossFilter: (series: TableChartSeries, point: TableChartPoint) => void
    clearChartCrossFilter: (
        seriesOrList?: TableChartSeries | readonly TableChartSeries[],
    ) => void
    getActiveChartBucketKeys: (series: TableChartSeries) => string[]
    isChartCrossFilterActive: (series: TableChartSeries) => boolean
    currency: ComputedRef<string | null>
    fxMeta: ComputedRef<TableFxMeta | null>
    setCurrency: (currency: string | null) => void
    canToggleCurrency: ComputedRef<boolean>
    activeFilterPresets: ComputedRef<readonly string[]>
    toggleFilterPreset: (key: string) => void
    isBatchEditMode: Readonly<Ref<boolean>>
    toggleBatchEditMode: (enabled?: boolean) => void
    dirtyCells: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>
    hasUnsavedChanges: ComputedRef<boolean>
    isOffline: Readonly<Ref<boolean>>
    batchCommitError: Readonly<Ref<string | null>>
    isCommittingBatch: ComputedRef<boolean>
    stageCellChange: (
        rowKey: string,
        columnKey: string,
        value: unknown,
        options?: StageCellChangeOptions,
    ) => void
    revertCellChange: (rowKey: string, columnKey: string) => void
    discardAiStagedChanges: () => void
    aiStagedCount: ComputedRef<number>
    commitBatchChanges: () => Promise<BatchComponentInteractionResponse<TCells>>
    discardBatchChanges: () => void
    pinRow: (rowKey: string, position: 'top' | 'bottom' | false) => void
    pinnedRowCache: Readonly<Ref<Record<string, TableRow<TCells>>>>
    selectedRowCache: Readonly<Ref<Record<string, TableRow<TCells>>>>
    isDatePaginated: ComputedRef<boolean>
    setDateWindow: (start: string, end: string, period?: DatePeriod) => void
    setDatePeriod: (period: DatePeriod, anchorIso?: string) => void
    previousDateWindow: () => void
    nextDateWindow: () => void
    goToTodayDateWindow: (period?: DatePeriod) => void
    canComparePeriods: ComputedRef<boolean>
    comparisonMode: ComputedRef<ComparisonMode>
    comparisonMeta: ComputedRef<ComparisonMeta | null>
    isComparisonActive: ComputedRef<boolean>
    setComparisonMode: (
        mode: ComparisonMode,
        customRange?: { start?: string | null; end?: string | null },
    ) => void
    clearComparison: () => void
    isCommandPaletteOpen: Readonly<Ref<boolean>>
    openCommandPalette: () => void
    closeCommandPalette: () => void
    activeLockKeys: Readonly<Ref<ReadonlySet<string>>>
    acquireRowLock: (rowKey: string) => Promise<boolean>
    releaseRowLock: (rowKey: string, useBeacon?: boolean) => Promise<void>
    getRowLock: (rowKey: string) => RowLockInfo | null
    isRowLockedByOther: (row: TableRow<TCells>) => boolean
    pendingUpdatesCount: Readonly<Ref<number>>
    applyRealtimeUpdates: () => Promise<void>
    dismissRealtimeUpdates: () => void
    canReorder: ComputedRef<boolean>
    reorderDisabledReason: ComputedRef<string | null>
    isReordering: Readonly<Ref<boolean>>
    reorderAnnouncement: Readonly<Ref<string>>
    reorderRows: (
        orderedKeys: string[],
        context?: { afterKey?: string | null | undefined; beforeKey?: string | null | undefined },
    ) => Promise<boolean>
    moveRow: (rowKey: string, direction: 'up' | 'down') => Promise<boolean>
    highlightedRowKey: Readonly<Ref<string | null>>
    loadRowDetails: (rowKey: string, force?: boolean) => Promise<void>
    triggerRowAction: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
    copyRowsToClipboard: (format: ClipboardFormat, scope?: ClipboardScope) => Promise<string>
    compareModalRows: Readonly<Ref<readonly TableRow<TCells>[] | null>>
    compareModalOptions: Readonly<Ref<CompareModalOpenOptions | null>>
    openCompareModal: (
        rows?: readonly TableRow<TCells>[],
        options?: CompareModalOpenOptions,
    ) => void
    closeCompareModal: () => void
    merge?: UseTableMergeReturn<TCells> | undefined
    mergeModal?: Readonly<Ref<MergeModalState<TCells> | null>> | undefined
    mergeModalState?: Readonly<Ref<MergeModalState<TCells> | null>> | undefined
    openMergeModal?:
        | ((action: ActionSchema, rows?: readonly TableRow<TCells>[]) => Promise<void>)
        | undefined
    closeMergeModal?: (() => void) | undefined
    detailFocusTarget: Readonly<Ref<RowDrillDownFocusTarget | null>>
    drillDownRowCache: Readonly<Ref<Record<string, TableRow<TCells>>>>
    virtualWindow: ComputedRef<VirtualWindowState>
    scrollToRow: (index: number) => void
    /**
     * Re-measure rendered virtual rows now. The grid measures after every render and on density, wrap,
     * column and window-resize changes; use this for growth it cannot observe (late images/fonts,
     * external CSS). No-op when not virtualized.
     */
    remeasure: () => void
    virtualChunkStats: ComputedRef<VirtualChunkStats>
    attachmentDrawer: Readonly<Ref<AttachmentDrawerState | null>>
    uploadingAttachmentKeys: Readonly<Ref<ReadonlySet<string>>>
    attachmentErrors?: Readonly<Ref<Record<string, string>>> | undefined
    openAttachmentDrawer: (
        rowKey: string,
        columnKey: string,
        initialIndex?: number,
    ) => Promise<void>
    closeAttachmentDrawer: () => void
    selectAttachmentIndex?: ((index: number) => void) | undefined
    navigateAttachment?: ((direction: 'prev' | 'next') => void) | undefined
    uploadAttachments: (
        rowKey: string,
        columnKey: string,
        files: FileList | File[],
    ) => Promise<AttachmentUploadResponse | null>
    deleteAttachment: (
        rowKey: string,
        columnKey: string,
        attachmentId: string,
    ) => Promise<boolean>
    clearAttachmentError?: ((rowKey: string, columnKey: string) => void) | undefined
    ai: UseTableAiReturn<TCells>
    changeHistory: UseChangeHistoryReturn<TCells>
    frozenSnapshots?: UseFrozenSnapshotsReturn<TCells> | undefined
    breakGlass: UseBreakGlassRevealReturn
    comments: UseTableCommentsReturn
    hygiene: UseTableHygieneReturn
}

export interface PivotDrillThroughPayload {
    filters: Record<string, FilterValue>
    queryParams?: Record<string, string | string[]> | undefined
    rowKeys?: readonly string[] | undefined
    colKeys?: readonly string[] | undefined
    measureKey?: string | undefined
}

export interface FrozenSnapshotArchiveQuery {
    page: number
    per_page: number
    search: string
    sort: SortClause[]
}

export interface UseFrozenSnapshotsReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    isEnabled: ComputedRef<boolean>
    isArchiveMode: ComputedRef<boolean>
    activeSnapshot: Readonly<Ref<FrozenSnapshotSummary | null>>
    activeIntegrity: Readonly<Ref<FrozenSnapshotIntegrity | null>>
    activeViewPayload: Readonly<Ref<FrozenSnapshotViewPayload<TCells> | null>>
    snapshots: Readonly<Ref<readonly FrozenSnapshotSummary[]>>
    listMeta: Readonly<Ref<FrozenSnapshotListResponse['meta'] | null>>
    isLoadingList: Readonly<Ref<boolean>>
    isCapturing: Readonly<Ref<boolean>>
    captureJobStatus: Readonly<Ref<FrozenSnapshotStatus | null>>
    isLoadingArchive: Readonly<Ref<boolean>>
    isSigningOff: Readonly<Ref<boolean>>
    isExporting: Readonly<Ref<boolean>>
    isLoadingDiff: Readonly<Ref<boolean>>
    isDeleting: Readonly<Ref<boolean>>
    diffResult: Readonly<Ref<FrozenSnapshotDiffResponse | null>>
    error: Readonly<Ref<string | null>>
    archiveRows: Readonly<Ref<readonly TableRow<TCells>[]>>
    archiveSummaries: Readonly<Ref<TableSummaries>>
    archiveMeta: Readonly<Ref<OffsetPaginationMeta | null>>
    archiveQuery: Readonly<Ref<FrozenSnapshotArchiveQuery>>
    clearError: () => void
    fetchSnapshots: (filters?: {
        status?: string | undefined
        search?: string | undefined
        page?: number | undefined
        per_page?: number | undefined
    }) => Promise<void>
    captureSnapshot: (input: {
        period_label: string
        description?: string | null | undefined
        retention_days?: number | null | undefined
        state?: Partial<TableQueryState> | undefined
    }) => Promise<FrozenSnapshotSummary | null>
    openSnapshot: (
        snapshotId: string,
        query?: Partial<FrozenSnapshotArchiveQuery>,
    ) => Promise<void>
    exitArchiveMode: () => void
    signOffSnapshot: (
        snapshotId: string,
        input: {
            sign_off_role?: string | null | undefined
            attestation_note?: string | null | undefined
            break_glass?: boolean | undefined
            break_glass_reason?: string | null | undefined
        },
    ) => Promise<FrozenSnapshotSummary | null>
    exportSnapshot: (snapshotId: string, format: string) => Promise<void>
    loadLiveDiff: (
        snapshotId: string,
        page?: number,
        filter?: 'all' | 'modified' | 'added' | 'removed',
    ) => Promise<void>
    deleteSnapshot: (snapshotId: string) => Promise<boolean>
}

export interface PendingBreakGlassRevealRequest {
    rowKey: string
    columnKey: string
    columnLabel: string
    maskedValue?: string | undefined
    config: BreakGlassRevealSchema
    triggerEl?: HTMLElement | null | undefined
}

export interface ActiveBreakGlassReveal {
    rowKey: string
    columnKey: string
    auditId: string
    value: string | null
    ttlSeconds: number
    expiresAt: string
    expiresAtMs: number
    allowCopy: boolean
    auditCopy: boolean
    blurOnWindowLoseFocus: boolean
    remaskOnPrint: boolean
}

export type BreakGlassQuotaInfo = BreakGlassQuotaStatus

export interface BreakGlassRevealSubmitInput {
    reasonCode?: string | null | undefined
    reasonNote?: string | null | undefined
}

export interface UseBreakGlassRevealOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema> | Readonly<Ref<TableSchema>>
    endpoints: ComputedRef<TableEndpoints> | Readonly<Ref<TableEndpoints>>
    rows: ComputedRef<readonly TableRow<TCells>[]> | Readonly<Ref<readonly TableRow<TCells>[]>>
    httpClient: TableHttpClient
    t?: TabulaTranslator | undefined
}

export interface UseBreakGlassRevealReturn {
    pendingRequest: Readonly<Ref<PendingBreakGlassRevealRequest | null>>
    activeReveals: Readonly<Ref<ReadonlyMap<string, ActiveBreakGlassReveal>>>
    isSubmitting: Readonly<Ref<boolean>>
    submitError: Readonly<Ref<string | null>>
    validationErrors: Readonly<Ref<Record<string, string[]>>>
    stepUpRequired: Readonly<Ref<boolean>>
    reauthUrl: Readonly<Ref<string | null>>
    lastQuota: Readonly<Ref<BreakGlassQuotaInfo | null>>
    copiedCellKey: Readonly<Ref<string | null>>
    nowMs: Readonly<Ref<number>>
    openRevealPrompt: (request: PendingBreakGlassRevealRequest) => void
    cancelRevealPrompt: () => void
    validateReveal: (
        input?: BreakGlassRevealSubmitInput & { validateOnly?: string[] | undefined },
    ) => Promise<boolean>
    submitReveal: (input?: BreakGlassRevealSubmitInput) => Promise<ActiveBreakGlassReveal | null>
    remask: (rowKey: string, columnKey: string) => void
    remaskAll: () => void
    getReveal: (rowKey: string, columnKey: string) => ActiveBreakGlassReveal | null
    auditCopy: (rowKey: string, columnKey: string) => Promise<void>
}

export interface AttachmentDrawerState {
    rowKey: string
    columnKey: string
    columnLabel: string
    items: readonly AttachmentItem[]
    selectedIndex: number
    canUpload: boolean
    canDelete: boolean
    isLoading: boolean
    error: string | null
    uploadProgress: number | null
    uploadError: string | null
    deleteError: string | null
    deletingId: string | null
    schemaProps: Partial<AttachmentCellSchemaProps>
}

export interface UseTableAttachmentsOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    findRow?: ((rowKey: string) => TableRow<TCells> | undefined) | undefined
    patchRow: (rowKey: string, nextRow: TableRow<TCells>) => void
    transport: TableTransport<TableRow<TCells>>
    httpClient: TableHttpClient
    pluginTranslator?: TabulaTranslator | undefined
    isRowLockedByOther?: ((row: TableRow<TCells>) => boolean) | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableAttachmentsReturn {
    attachmentDrawer: Readonly<Ref<AttachmentDrawerState | null>>
    uploadingAttachmentKeys: Readonly<Ref<ReadonlySet<string>>>
    attachmentErrors: Readonly<Ref<Record<string, string>>>
    openAttachmentDrawer: (
        rowKey: string,
        columnKey: string,
        initialIndex?: number,
    ) => Promise<void>
    closeAttachmentDrawer: () => void
    selectAttachmentIndex: (index: number) => void
    navigateAttachment: (direction: 'prev' | 'next') => void
    uploadAttachments: (
        rowKey: string,
        columnKey: string,
        files: FileList | File[],
    ) => Promise<AttachmentUploadResponse | null>
    deleteAttachment: (
        rowKey: string,
        columnKey: string,
        attachmentId: string,
    ) => Promise<boolean>
    clearAttachmentError: (rowKey: string, columnKey: string) => void
    clearListCache: () => void
}

export interface FormulaInputPayload {
    key?: string | undefined
    label: string
    expression: string
    format: FormulaOutputFormat
    decimals?: number | undefined
    currency?: string | null | undefined
    currency_code?: string | null | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    sql_sortable?: boolean | undefined
}

export interface UseFormulaColumnsOptions {
    transport?: TableTransport | undefined
    endpoints?: ComputedRef<TableEndpoints> | TableEndpoints | undefined
    precognition?: MaybeRefOrGetter<boolean> | undefined
    refresh?:
        | ((options?: {
              forceWriteConnection?: boolean | undefined
              include?: readonly IncludeSection[] | undefined
          }) => Promise<void>)
        | undefined
}

export interface UseFormulaColumnsReturn {
    formulas: ComputedRef<TableFormulasSchema | null>
    canManage: ComputedRef<boolean>
    canCreateMore: ComputedRef<boolean>
    isValidating: Readonly<Ref<boolean>>
    isSaving: Readonly<Ref<boolean>>
    validationError: Readonly<Ref<string | null>>
    diagnostic: Readonly<Ref<FormulaDiagnosticSchema | null>>
    previewResult: Readonly<Ref<ValidateFormulaResponse | null>>
    clearValidation: () => void
    validateExpression: (
        input: FormulaInputPayload,
        formulaId?: string | null,
    ) => Promise<ValidateFormulaResponse | null>
    saveFormula: (input: FormulaInputPayload) => Promise<SaveFormulaColumnResponse | null>
    updateFormula: (
        formulaId: string,
        input: FormulaInputPayload,
    ) => Promise<SaveFormulaColumnResponse | null>
    deleteFormula: (formulaId: string) => Promise<DeleteFormulaColumnResponse | null>
}

export interface ViewModeComponentProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TProps = Record<string, unknown>,
> {
    table: UseServerTableReturn<TCells>
    rows: readonly TableRow<TCells>[]
    schema: TableSchema
    meta: PaginationMeta
    viewProps: TProps
    viewOptions?: Record<string, ViewOptionValue> | undefined
    pivot?: PivotPayload | null | undefined
    isFetching: boolean
    isPlaceholderData: boolean
    resolveCellComponent: (col: ColumnSchema) => Component | null
    invokeCellInteraction: UseServerTableReturn<TCells>['invokeCellInteraction']
    invokeViewModeAction?: UseServerTableReturn<TCells>['invokeViewModeAction'] | undefined
    triggerRowAction: UseServerTableReturn<TCells>['triggerRowAction']
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
    topScrollbar?: boolean | undefined
    maxHeight?: string | number | null | undefined
}

export interface CellSlotProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TValue = unknown,
> {
    row: TableRow<TCells>
    value: TValue
    cell: Cell<ServerTableFeatures, TableRow<TCells>, unknown>
    column: ColumnSchema
    invoke: (
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
}

export interface HeaderSlotProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>
    column: ColumnSchema
    table: UseServerTableReturn<TCells>
}

export interface FilterSlotProps {
    filter: FilterSchema
    value: FilterValue
    setValue: (value: FilterValue) => void
}

export interface TableSkeletonProps {
    rows?: number | undefined
    columns?: number | undefined
    maxHeight?: string | number | null | undefined
    ui?: DataTableUiClasses | undefined
}

export interface DataTableProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    initial: TableInitialPayload<TCells> | undefined
    options?: UseServerTableOptions<TCells> | undefined
    transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
    components?: Record<string, TableComponentEntry> | undefined
    views?: Record<string, TableComponentEntry> | undefined
    builtInCellComponents?: Record<string, TableComponentEntry> | undefined
    builtInViewModes?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
    variant?: 'default' | 'embedded' | undefined
    skeletonRows?: number | undefined
    skeletonColumns?: number | undefined
    topScrollbar?: boolean | undefined
    maxHeight?: string | number | null | undefined
}

export interface DataTableEmits<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    action: [event: FrontendActionEvent<TCells>]
    error: [error: Error]
}

export type DataTableDynamicSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = {
    [key: `cell-${string}`]: ((props: CellSlotProps<TCells>) => unknown) | undefined
    [key: `header-${string}`]: ((props: HeaderSlotProps<TCells>) => unknown) | undefined
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
    [key: `summary-${string}`]:
        | ((props: {
              summaries: readonly TableSummaryItem[]
              column: ColumnSchema
              comparison?: ComparisonMeta | null | undefined
          }) => unknown)
        | undefined
    [key: `chart-${string}`]: ((props: { series: TableChartSeries }) => unknown) | undefined
}

export type DataTableNamedSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = {
    loading?: (() => unknown) | undefined
    tabs?:
        | ((props: {
              tabs: readonly TableTabSchema[]
              activeTab: string | null
              setTab: (tabKey: string | null) => void
              tabCounts: Record<string, number>
          }) => unknown)
        | undefined
    toolbar?: ((props: { table: UseServerTableReturn<TCells> }) => unknown) | undefined
    'toolbar-actions'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              headerActions: readonly ActionSchema[]
          }) => unknown)
        | undefined
    'bulk-bar'?: ((props: { table: UseServerTableReturn<TCells> }) => unknown) | undefined
    'quick-create'?:
        | ((props: { table: UseServerTableReturn<TCells>; config: QuickCreateSchema }) => unknown)
        | undefined
    'mobile-card'?:
        | ((props: {
              row: TableRow<TCells>
              columns: readonly ColumnSchema[]
              table: UseServerTableReturn<TCells>
          }) => unknown)
        | undefined
    'row-detail'?:
        | ((props: {
              row: TableRow<TCells>
              detail: RowDetailPayload | null
              isLoading: boolean
              error: string | null
              retry: () => Promise<void>
          }) => unknown)
        | undefined
    'row-actions'?:
        | ((props: {
              row: TableRow<TCells>
              actions: readonly ActionSchema[]
              trigger: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
          }) => unknown)
        | undefined
    'action-dry-run-preview'?:
        | ((props: {
              dialog: PendingActionDialogState<TCells>
              dryRun: ActionDryRunState
              refreshPreview: () => Promise<BulkActionDryRunResponse | null>
          }) => unknown)
        | undefined
    filters?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              filters: readonly FilterSchema[]
          }) => unknown)
        | undefined
    'filter-chips'?:
        | ((props: {
              chips: readonly ActiveFilterChip[]
              clearFilter: (key: string) => void
              clearAll: () => void
          }) => unknown)
        | undefined
    error?: ((props: { error: Error; retry: () => void }) => unknown) | undefined
    empty?:
        | ((props: {
              hasActiveFilters: boolean
              emptyState: EmptyStateSchema
              clearFilters: () => void
          }) => unknown)
        | undefined
    pagination?:
        | ((props: {
              meta: PaginationMeta
              table: UseServerTableReturn<TCells>
          }) => unknown)
        | undefined
    'ai-bar'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
          }) => unknown)
        | undefined
    'ai-summary'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
          }) => unknown)
        | undefined
    'ai-action-confirm-modal'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
              proposal: AiActionProposalResponse | null
          }) => unknown)
        | undefined
    'formatting-modal'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              open: boolean
              close: () => void
          }) => unknown)
        | undefined
    'ai-formatting-prompt'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
              open: boolean
              close: () => void
          }) => unknown)
        | undefined
    'ai-formatting-preview'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
              editInModal: () => void
          }) => unknown)
        | undefined
    'ai-saved-view'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
              open: boolean
              close: () => void
          }) => unknown)
        | undefined
    'ai-what-if'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
          }) => unknown)
        | undefined
    'ai-diagnostics'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              ai: UseTableAiReturn<TCells>
          }) => unknown)
        | undefined
    'record-merge-modal'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              merge: UseTableMergeReturn<TCells>
              close: () => void
          }) => unknown)
        | undefined
    'hygiene-drawer'?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              hygiene: UseTableHygieneReturn
              close: () => void
          }) => unknown)
        | undefined
}

export type DataTableSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = DataTableDynamicSlots<TCells> & DataTableNamedSlots<TCells>

export interface GridCellCoord {
    rowKey: string
    colKey: string
}

export interface NormalizedGridCellRange {
    startRowIdx: number
    endRowIdx: number
    startColIdx: number
    endColIdx: number
    rowKeys: readonly string[]
    colKeys: readonly string[]
    cellCount: number
}

export type SkippedCellReason =
    | 'locked'
    | 'masked'
    | 'unauthorized'
    | 'non_editable'
    | 'invalid_coercion'
    | 'out_of_bounds'

export interface SpreadsheetBatchSummary {
    stagedCount: number
    skippedCount: number
    skippedByReason: Record<SkippedCellReason, number>
}

export interface PendingLargePasteState {
    cellCount: number
    rowCount: number
    skippedCount: number
    skippedByReason: Record<SkippedCellReason, number>
}

export interface UseGridRangeSelectionReturn {
    anchor: Readonly<Ref<GridCellCoord | null>>
    focus: Readonly<Ref<GridCellCoord | null>>
    activeRange: ComputedRef<NormalizedGridCellRange | null>
    isDragging: Readonly<Ref<boolean>>
    isCellInRange: (rowKey: string, colKey: string) => boolean
    isAnchorCell: (rowKey: string, colKey: string) => boolean
    isRangeBottomRight: (rowKey: string, colKey: string) => boolean
    selectCell: (coord: GridCellCoord) => void
    extendToCell: (coord: GridCellCoord) => void
    moveFocus: (dRow: number, dCol: number, extend?: boolean) => void
    clearRange: () => void
    onCellPointerDown: (event: PointerEvent, coord: GridCellCoord) => void
    onCellPointerEnter: (coord: GridCellCoord) => void
}

export interface UseSpreadsheetEditingReturn {
    fillPreviewRange: Readonly<Ref<NormalizedGridCellRange | null>>
    isDraggingFill: Readonly<Ref<boolean>>
    pendingLargePaste: Readonly<Ref<PendingLargePasteState | null>>
    canUndoSpreadsheet: ComputedRef<boolean>
    onFillHandlePointerDown: (event: PointerEvent) => void
    onCellFillHover: (coord: GridCellCoord) => void
    handleCopyEvent: (event: ClipboardEvent) => boolean
    handlePasteEvent: (event: ClipboardEvent) => boolean
    confirmPendingPaste: () => SpreadsheetBatchSummary | null
    cancelPendingPaste: () => void
    undoLastSpreadsheetOp: () => boolean
    stageSpreadsheetMutations: (
        entries: readonly {
            rowKey: string
            colKey: string
            value: unknown
            interaction?: string | undefined
            payload?: Record<string, unknown> | undefined
        }[],
        label?: string,
    ) => SpreadsheetBatchSummary
}

export type GridFindReplaceMode = 'find' | 'replace'

export type GridFindScope = 'all_visible' | 'selection'

export interface GridFindMatch {
    rowKey: string
    colKey: string
    rowIdx: number
    colIdx: number
    text: string
}

export interface UseGridFindReplaceReturn {
    isOpen: Readonly<Ref<boolean>>
    mode: Readonly<Ref<GridFindReplaceMode>>
    query: Ref<string>
    replacement: Ref<string>
    matchCase: Ref<boolean>
    wholeCell: Ref<boolean>
    useRegex: Ref<boolean>
    regexError: ComputedRef<string | null>
    scope: Ref<GridFindScope>
    matches: ComputedRef<readonly GridFindMatch[]>
    activeMatchIndex: Readonly<Ref<number>>
    activeMatch: ComputedRef<GridFindMatch | null>
    open: (mode?: GridFindReplaceMode) => void
    close: () => void
    nextMatch: () => void
    prevMatch: () => void
    replaceCurrent: () => boolean
    replaceAll: () => SpreadsheetBatchSummary
}

export interface TableHygieneScanProgress {
    scanId: string
    status: HygieneScanStatus
    processedRows: number
    totalRows: number
    error: string | null
}

export interface UseTableHygieneReturn {
    isEnabled: ComputedRef<boolean>
    isDrawerOpen: Readonly<Ref<boolean>>
    activeTab: Ref<HygieneTab>
    summary: ComputedRef<TableHygieneSummaryPayload | null>
    rules: Readonly<Ref<readonly HygieneRuleSummaryItem[]>>
    issues: Readonly<Ref<readonly HygieneIssueItem[]>>
    issuesMeta: Readonly<Ref<Omit<HygieneIssuesPagePayload, 'data'> | null>>
    clusters: Readonly<Ref<readonly DuplicateClusterItem[]>>
    isLoading: Readonly<Ref<boolean>>
    isScanning: Readonly<Ref<boolean>>
    scanProgress: Readonly<Ref<TableHygieneScanProgress | null>>
    error: Readonly<Ref<string | null>>
    openDrawer: (tab?: HygieneTab) => Promise<void>
    closeDrawer: () => void
    fetchHygiene: (params?: TableHygieneListParams) => Promise<void>
    refresh: () => Promise<void>
    triggerScan: (scope?: HygieneScanScope) => Promise<void>
    dismissCluster: (clusterKey: string, reason?: string) => Promise<boolean>
    restoreCluster: (clusterKey: string) => Promise<boolean>
    clearError: () => void
}

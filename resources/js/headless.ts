export {
    serverTableFeatures,
    useServerTable,
} from './composables/useServerTable'
export {
    buildFrozenSnapshotUrl,
    useFrozenSnapshots,
} from './composables/useFrozenSnapshots'
export type { UseFrozenSnapshotsOptions } from './composables/useFrozenSnapshots'
export { useClientPreferences } from './composables/useClientPreferences'
export type {
    UseClientPreferencesOptions,
    UseClientPreferencesReturn,
} from './composables/useClientPreferences'
export {
    tableLinkBus,
    useTableLinkBus,
} from './composables/useTableLinkBus'
export type { TableLinkBus } from './composables/useTableLinkBus'
export { useTableExport } from './composables/useTableExport'
export type { UseTableExportOptions, UseTableExportReturn } from './composables/useTableExport'
export { useTableImport } from './composables/useTableImport'
export type { UseTableImportOptions, UseTableImportReturn } from './composables/useTableImport'
export { useTableAttachments } from './composables/useTableAttachments'
export { buildAppliedUiSnapshot, buildProposalChipKey, useTableAi } from './composables/useTableAi'
export {
    combineVoicePrompt,
    isSpeechRecognitionSupported,
    normalizeSpeechLocale,
    resolveSpeechRecognitionConstructor,
    useAiVoiceInput,
} from './composables/useAiVoiceInput'
export {
    buildBreakGlassCellKey,
    isBreakGlassNoteRequired,
    useBreakGlassReveal,
    validateBreakGlassJustification,
} from './composables/useBreakGlassReveal'
export {
    useComponentInteractions,
} from './composables/useComponentInteractions'
export type {
    UseComponentInteractionsOptions,
    UseComponentInteractionsReturn,
} from './composables/useComponentInteractions'
export { useTableActions } from './composables/useTableActions'
export { useTableComments } from './composables/useTableComments'
export type { UseTableCommentsOptions } from './composables/useTableComments'
export {
    evaluateActionFieldCondition,
    isActionFieldRequired,
    isActionFieldVisible,
    resolveActionFieldOptions,
} from './utils/actionFields'
export type {
    UseTableActionsOptions,
    UseTableActionsReturn,
} from './composables/useTableActions'
export { useTableMerge } from './composables/useTableMerge'
export type {
    MergeConflictState,
    MergeModalState,
    UseTableMergeOptions,
    UseTableMergeReturn,
} from './composables/useTableMerge'
export {
    UrlStateCoordinator,
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
    urlStateCoordinator,
    useUrlStateCoordinator,
} from './composables/useUrlStateCoordinator'
export type {
    InertiaRouterAdapter,
    UrlSyncOptions,
} from './composables/useUrlStateCoordinator'
export {
    TABULA_INJECTION_KEY,
    TabulaPlugin,
    createDefaultTabulaContext,
    useTabulaContext,
} from './plugin'
export {
    provideTabulaCellEnv,
    useTabulaCellEnv,
} from './cells/cellEnv'
export type { TabulaCellEnvironment, TabulaCellEnvironmentInput } from './cells/cellEnv'
export {
    TableHttpError,
    buildActionModalUrl,
    buildAttachmentDeleteUrl,
    buildAttachmentsUrl,
    buildFilterOptionsUrl,
    buildFlatQueryParams,
    buildRowDetailsUrl,
    buildRowHistoryUrl,
    buildTableGetUrl,
    createBaseTransportWriteMethods,
    createPayloadBindings,
    generateIdempotencyKey,
    patchRowsInPayload,
    triggerBlobDownload,
    triggerUrlDownload,
} from './transports/types'
export type { BuildQueryParamsOptions, PayloadBindings } from './transports/types'
export { createDefaultHttpClient } from './transports/httpClient'
export { createFetchTransport } from './transports/fetchTransport'
export { createInertiaTransport } from './transports/inertiaTransport'
export { resolveTransport } from './transports/resolveTransport'
export type { ResolveTransportInput } from './transports/resolveTransport'
export {
    formatDate,
    formatMoney,
    formatNumber,
    formatSummaryItem,
    getCurrencyExponent,
    majorToMinorUnits,
    minorToMajorInputString,
    translate,
} from './formatters'
export {
    defaultIcons,
    resolveIcon,
} from './icons'
export { useDialogFocusTrap } from './composables/useDialogFocusTrap'
export {
    TableSearchCoordinator,
    tableSearchCoordinator,
    useFederatedTableSearch,
} from './composables/useFederatedTableSearch'
export type {
    FederatedTableRegistration,
    FederatedTableStatus,
    UseFederatedTableSearchOptions,
    UseFederatedTableSearchReturn,
} from './composables/useFederatedTableSearch'
export { useBatchCellEditing } from './composables/useBatchCellEditing'
export type {
    UseBatchCellEditingOptions,
    UseBatchCellEditingReturn,
} from './composables/useBatchCellEditing'
export { useRowLocking } from './composables/useRowLocking'
export type {
    UseRowLockingOptions,
    UseRowLockingReturn,
} from './composables/useRowLocking'
export { useChangeHistory } from './composables/useChangeHistory'
export type { UseChangeHistoryOptions } from './composables/useChangeHistory'
export { useEchoBroadcast } from './composables/useEchoBroadcast'
export type {
    UseEchoBroadcastOptions,
    UseEchoBroadcastReturn,
} from './composables/useEchoBroadcast'
export { useFormulaColumns } from './composables/useFormulaColumns'
export {
    copyTextToClipboard,
    formatCellDisplayValue,
    formatRowsForClipboard,
} from './utils/clipboard'
export { isSameOriginSafeUrl, sanitizeSafeUrl } from './utils/url'
export type { SanitizeSafeUrlOptions } from './utils/url'
export {
    WEEKDAY_OPTIONS,
    applyCadencePresetChange,
    buildAutomationViewState,
    buildDefaultCadence,
    collectRemainingFieldErrors,
    formatAlertConditionSummary,
    formatCadenceSummary,
    getAutomationStatusTone,
    getAvailableTimezones,
    normalizeCadenceForSubmit,
    parseRecipientDraftTokens,
    resolveEffectiveTargetMode,
    useTableAutomations,
    validateRecipientsLocally,
} from './composables/useTableAutomations'
export type {
    UseTableAutomationsOptions,
    UseTableAutomationsReturn,
} from './composables/useTableAutomations'
export {
    extractApprovalTrailData,
    extractPartialFailures,
    formatApprovalProgress,
    formatSlaRemaining,
} from './utils/approvals'
export type { FormatSlaRemainingOptions } from './utils/approvals'
export {
    formatTriageCurrencyTotals,
    formatTriageHours,
} from './utils/aiApprovalTriage'
export {
    formatAiExecutiveBrief,
    formatBriefTimestamp,
    resolveBriefTitle,
    sanitizeBriefSnapshotUrl,
    copyAiExecutiveBrief,
    extractBriefScopeChips,
} from './utils/aiBriefFormatter'
export {
    buildComparisonAriaLabel,
    buildSparklineSrSummary,
    computeSparklineGeometry,
    formatComparisonDelta,
    formatComparisonPercent,
    formatComparisonScalarValue,
    formatSingleMetricAriaSegment,
    isMultiCurrencyComparison,
    resolveComparisonModeShortLabel,
} from './utils/comparisonSparkline'
export type {
    SparklineGeometry,
    SparklineGeometryOptions,
    SparklinePointCoord,
} from './utils/comparisonSparkline'
export type {
    AiExecutiveBriefInput,
    CopyAiBriefResult,
} from './utils/aiBriefFormatter'
export {
    applyImpactDelta,
    buildActionImpactPreview,
    buildBatchEditImpactPreview,
} from './utils/aiImpactPreview'
export {
    buildAttachmentAcceptAttribute,
    coerceAttachmentCellValue,
    formatFileSize,
    hasExternalFileDrag,
    isActiveContentMime,
    isAttachmentCellValue,
    resolveAttachmentIconName,
    resolvePreviewKind,
    validateAttachmentFileClient,
} from './utils/attachments'
export type {
    AttachmentClientValidationOptions,
    AttachmentClientValidationResult,
} from './utils/attachments'
export {
    encodeGroupPath,
    flattenGroupTree,
} from './utils/grouping'
export type { FlattenedGroupNode } from './utils/grouping'
export {
    OTHER_BUCKET_KEY,
    buildClearChartCrossFilterPatch,
    dateBucketKeyToRange,
    getChartCrossFilterKeys,
    isChartCrossFilterActive,
    isChartPointActive,
    isChartPointInteractive,
    parseCrossFilterBoolean,
    resolveActiveChartBucketKeys,
    resolveActiveChartCompositeKeys,
    resolveChartPointFilterPatch,
    resolveCompositeChartPointFilterPatch,
    toChartCompositeKey,
} from './utils/chartCrossFilter'
export type {
    ChartDateBucket,
    DateBucketRange,
} from './utils/chartCrossFilter'
export {
    PIVOT_ALL_ROWS_KEY,
    PIVOT_NULL_SEGMENT,
    PIVOT_TOTAL_COL_KEY,
    PIVOT_UNASSIGNED_KEY,
    buildNormalizedPivotViewOptions,
    buildPivotDrillThrough,
    buildPivotDrillThroughQueryParams,
    buildPivotHeaderRows,
    computePivotTotalsSummary,
    extractStringArrayOption,
    flattenPivotRows,
    formatPivotCellValue,
    getPivotCalculationLabel,
    getPivotTruncationMessages,
    isPivotCellDrillable,
    isPivotTruncationActive,
    moveArrayItem,
    resolvePivotDimensionByKey,
} from './utils/pivot'
export type {
    FlattenedPivotRow,
    PivotDrillThroughResult,
    PivotHeaderCell,
    PivotOptionsPatch,
    PivotTotalsSummary,
} from './utils/pivot'
export {
    buildFeedItemUrl,
    sanitizeFeedUrl,
    useTableFeeds,
} from './composables/useTableFeeds'
export type {
    CreatedFeedSecret,
    UseTableFeedsOptions,
    UseTableFeedsReturn,
} from './composables/useTableFeeds'
export { usePartnerPortal } from './composables/usePartnerPortal'
export type {
    PartnerPortalStatus,
    PortalTerminationReason,
    UsePartnerPortalOptions,
    UsePartnerPortalReturn,
} from './composables/usePartnerPortal'
export {
    MAX_SAFE_REGEX_LENGTH,
    applyCellReplacement,
    coerceCellInput,
    createEmptySkippedCounts,
    detectFillSeries,
    findCellMatches,
    formatMoneyDraftValue,
    gridCellCoordKey,
    isCellEditableForRow,
    normalizeCellRange,
    parseTsvClipboard,
    serializeRangeToTsv,
    serializeTsv,
    serializeTsvCell,
    validateSafeRegex,
} from './utils/spreadsheet'
export type {
    CellEditabilityResult,
    CoerceCellResult,
    FillSeriesGenerator,
    FillSeriesKind,
    FindCellMatchesOptions,
    SafeRegexResult,
    SerializeRangeToTsvOptions,
} from './utils/spreadsheet'
export { useGridRangeSelection } from './composables/useGridRangeSelection'
export type {
    UseGridRangeSelectionExtendedReturn,
    UseGridRangeSelectionOptions,
} from './composables/useGridRangeSelection'
export { useSpreadsheetEditing } from './composables/useSpreadsheetEditing'
export type {
    SpreadsheetMutationEntry,
    UseSpreadsheetEditingExtendedReturn,
    UseSpreadsheetEditingOptions,
} from './composables/useSpreadsheetEditing'
export { useGridFindReplace } from './composables/useGridFindReplace'
export type {
    UseGridFindReplaceExtendedReturn,
    UseGridFindReplaceOptions,
} from './composables/useGridFindReplace'
export {
    buildHygieneDuplicateDismissUrl,
    useTableHygiene,
} from './composables/useTableHygiene'
export type {
    UseTableHygieneExtendedReturn,
    UseTableHygieneOptions,
} from './composables/useTableHygiene'
export type * from './types/index'

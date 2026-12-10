export {
    serverTableFeatures,
    useServerTable,
} from './composables/useServerTable'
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
export { buildAppliedUiSnapshot, buildProposalChipKey, useTableAi } from './composables/useTableAi'
export {
    combineVoicePrompt,
    isSpeechRecognitionSupported,
    normalizeSpeechLocale,
    resolveSpeechRecognitionConstructor,
    useAiVoiceInput,
} from './composables/useAiVoiceInput'
export {
    useComponentInteractions,
} from './composables/useComponentInteractions'
export type {
    UseComponentInteractionsOptions,
    UseComponentInteractionsReturn,
} from './composables/useComponentInteractions'
export { useTableActions } from './composables/useTableActions'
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
    buildFilterOptionsUrl,
    buildFlatQueryParams,
    buildRowDetailsUrl,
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
export type * from './types/index'

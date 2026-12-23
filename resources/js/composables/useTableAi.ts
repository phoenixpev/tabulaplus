import { computed, onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type {
    ColumnOrderState,
    ColumnPinningState,
    ColumnVisibilityState,
} from '@tanstack/vue-table'
import { formatDate, resolveHttpErrorMessage, translate } from '../formatters'
import { TableHttpError, generateIdempotencyKey, serializeQueryStateKey } from '../transports/types'
import { buildInitialFieldValues, isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
import {
    VALID_DENSITIES,
    VALID_WRAP_MODES,
    buildSchemaDefaultColumnState,
    isSafePreferenceKey,
    mergeColumnOrder,
    sanitizeWrapModes,
} from '../utils/columnPreferences'
import {
    mergeFormattingRulesForDraft,
    stripTransientFormattingRule,
} from '../utils/formattingRules'
import { isPlainRecord } from '../utils/guards'
import { parseNumericPx } from '../utils/layout'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    sanitizeViewOptions,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import { buildActionImpactPreview, buildBatchEditImpactPreview } from '../utils/aiImpactPreview'
import { isSameOriginSafeUrl } from '../utils/url'
import { buildActionFieldInput, normalizeActionFieldErrors } from './useTableActions'
import type {
    AiActionDriftState,
    AiActionProposalStatus,
    AiAssistantMode,
    AiAsyncStatus,
    AiBatchEditStatus,
    AiBriefSnapshot,
    AiBudgetExceededInfo,
    AiChartSnapshot,
    AiCompoundStatus,
    AiConversationTurnEntry,
    AiFormattingStatus,
    AiQueryStatus,
    AiSavedViewDraft,
    AiSavedViewStatus,
    AiUiSnapshot,
    CompareModalOpenOptions,
    ComposedAiChartEntry,
    LastAppliedAiCompare,
    LastAppliedAiCompound,
    RowDrillDownAppliedSummary,
    RowDrillDownUndoSnapshot,
    RowPinningUndoSnapshot,
    SaveViewInput,
    UpdateViewInput,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type {
    ActionFieldSchema,
    ColumnSchema,
    TableDensity,
    TableSchema,
    WrapMode,
} from '../types/schema'
import type {
    FilterValue,
    NonPaginatedTableQueryState,
    TableQueryState,
    ViewOptionValue,
} from '../types/state'
import type {
    ActionExecutionPayload,
    AiActionItemsRequestPayload,
    AiActionItemsResponse,
    AiActionProposalResponse,
    AiActionProposeRequestPayload,
    AiAlertPrefill,
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiApprovalTriageRequestPayload,
    AiApprovalTriageResponse,
    AiBatchEditRequestPayload,
    AiBatchEditStagingResponse,
    AiBriefFormat,
    AiChartProposalSpec,
    AiChartResolveRequestPayload,
    AiChartResolveResponse,
    AiChartType,
    AiClarificationOption,
    AiClarificationPrompt,
    AiClarificationStateOverride,
    AiCompareRowsPreviewRow,
    AiCompoundProposalResponse,
    AiCompoundRequestPayload,
    AiCompoundSectionKey,
    AiConversationTurnWire,
    AiDiagnosticActionScope,
    AiDiagnosticLookupClause,
    AiDiagnosticRemediation,
    AiDiagnosticRequestPayload,
    AiDiagnosticResponse,
    AiExportPrefill,
    AiFormattingProposalResponse,
    AiFormattingRequestPayload,
    AiFormulaExistingDraft,
    AiFormulaProposalResponse,
    AiFormulaRequestPayload,
    AiImpactPreviewPerRuleCount,
    AiImpactPreviewRequestPayload,
    AiImpactPreviewResponse,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiIntentRoutePayload,
    AiIntentRouteWire,
    AiOutlierInvestigationCard,
    AiOutlierInvestigationRequestPayload,
    AiOutlierInvestigationResponse,
    AiPinnedRowsInput,
    AiPromptDeleteResponse,
    AiPromptLibraryListResponse,
    AiPromptMutationResponse,
    AiPromptSavePayload,
    AiPromptTemplateSchema,
    AiProposalImpactPreview,
    AiProposalOutcome,
    AiProposedChip,
    AiQueryIntent,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiQueryUiStatePayload,
    AiQuickCreateFieldMeta,
    AiQuickCreateMergeMode,
    AiQuickCreateMissingField,
    AiQuickCreateProposalResponse,
    AiQuickCreateRequestPayload,
    AiRoutedCapabilityToken,
    AiRoutedPartialFailure,
    AiRoutedProposalResponse,
    AiSavedViewClientViewSummary,
    AiSavedViewProposalResponse,
    AiSavedViewRequestPayload,
    AiSchedulePrefill,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiUiPatch,
    AiWhatIfRequestPayload,
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
    AiWorkflowPrefill,
    ConditionalFormattingRule,
    FormulaSaveSetPayload,
    SaveFormulaProposalInput,
    SavedViewSchema,
    SavedViewStateSchema,
    TableRow,
} from '../types/wire'

const MAX_CLIENT_PINNED_ROWS_PER_BAND = 50
const MAX_COMPOSED_CHARTS = 4

const GENERIC_HTTP_STATUS_MESSAGES = new Set([
    'bad gateway',
    'service unavailable',
    'too many requests',
    'gateway timeout',
    'internal server error',
    'unprocessable content',
    'unprocessable entity',
    'forbidden',
    'unauthorized',
    'http 403',
])

function isNonHtmlErrorMessage(value: unknown): value is string {
    if (typeof value !== 'string') {
        return false
    }
    const trimmed = value.trim()
    return (
        trimmed !== '' &&
        !trimmed.startsWith('<') &&
        !/^HTTP \d{3}$/i.test(trimmed) &&
        !GENERIC_HTTP_STATUS_MESSAGES.has(trimmed.toLowerCase())
    )
}

function extractServerErrorMessage(err: TableHttpError): string | null {
    const payloadMessage = err.payload?.message
    if (isNonHtmlErrorMessage(payloadMessage)) {
        return payloadMessage.trim()
    }

    const payloadError = err.payload?.error
    if (isNonHtmlErrorMessage(payloadError)) {
        return payloadError.trim()
    }

    if (isNonHtmlErrorMessage(err.message)) {
        return err.message.trim()
    }

    return null
}

function formatAiErrorDetail(err: unknown, primaryMessage: string): string | null {
    if (!(err instanceof TableHttpError)) {
        return null
    }
    const rawDetail = err.detail ?? err.payload?.detail
    if (typeof rawDetail !== 'string') {
        return null
    }
    const trimmed = rawDetail.trim()
    if (trimmed === '' || trimmed === primaryMessage.trim()) {
        return null
    }
    return trimmed
}

function extractBudgetExceededInfo(
    err: unknown,
    schema: TableSchema,
): AiBudgetExceededInfo | null {
    if (!(err instanceof TableHttpError) || !err.isTokenBudgetExceeded) {
        return null
    }

    let formattedResetAt: string | null = null
    if (err.resetAt !== null) {
        const parsed = new Date(err.resetAt)
        if (!Number.isNaN(parsed.getTime())) {
            const formatted = formatDate(parsed, {
                locale: schema.locale,
                timezone: schema.timezone,
                format: 'datetime',
            })
            if (formatted.trim() !== '') {
                formattedResetAt = formatted
            }
        }
    }

    return {
        scope: err.budgetScope,
        resetAt: err.resetAt,
        retryAfter: err.retryAfter,
        formattedResetAt,
    }
}

function isAbortError(err: unknown): boolean {
    if (err instanceof DOMException && err.name === 'AbortError') {
        return true
    }
    return err instanceof Error && err.name === 'AbortError'
}

function isUnsafeObjectKey(key: string): boolean {
    return key === '__proto__' || key === 'constructor' || key === 'prototype'
}

function cloneRecordValues(source: Record<string, unknown>): Record<string, unknown> {
    const cloned: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(source)) {
        if (isUnsafeObjectKey(key)) {
            continue
        }
        if (Array.isArray(value)) {
            cloned[key] = [...value]
        } else if (value !== null && typeof value === 'object') {
            cloned[key] = { ...(value as Record<string, unknown>) }
        } else {
            cloned[key] = value
        }
    }
    return cloned
}

function cloneErrorsMap(source: Record<string, string[]>): Record<string, string[]> {
    const cloned: Record<string, string[]> = {}
    for (const [key, msgs] of Object.entries(source)) {
        if (isUnsafeObjectKey(key) || !Array.isArray(msgs)) {
            continue
        }
        cloned[key] = [...msgs]
    }
    return cloned
}

function buildQuickCreateHighlightMap(
    proposal: AiQuickCreateProposalResponse,
): Record<string, AiQuickCreateFieldMeta> {
    const highlights: Record<string, AiQuickCreateFieldMeta> = {}
    for (const [fieldName, meta] of Object.entries(proposal.fields ?? {})) {
        if (isUnsafeObjectKey(fieldName)) {
            continue
        }
        if (
            meta.status === 'filled' ||
            meta.status === 'needs_review' ||
            meta.status === 'missing_required'
        ) {
            highlights[fieldName] = meta
        }
    }
    for (const missing of proposal.missing_required_fields ?? []) {
        if (isUnsafeObjectKey(missing.field)) {
            continue
        }
        if (!(missing.field in highlights)) {
            highlights[missing.field] = {
                field: missing.field,
                label: missing.label,
                status: 'missing_required',
                value: null,
                confidence: 0,
                source_excerpt: null,
                normalized_note: null,
                warnings: [],
                validation_errors: [],
            }
        }
    }
    return highlights
}

function buildMergedQuickCreateErrors(
    priorErrors: Record<string, string[]>,
    proposal: AiQuickCreateProposalResponse,
): Record<string, string[]> {
    const merged: Record<string, string[]> = {}
    for (const [key, msgs] of Object.entries(priorErrors)) {
        if (
            !isUnsafeObjectKey(key) &&
            key !== '_form' &&
            !Object.hasOwn(proposal.values ?? {}, key) &&
            !Object.hasOwn(proposal.fields ?? {}, key) &&
            msgs.length > 0
        ) {
            merged[key] = [...msgs]
        }
    }
    for (const [key, msgs] of Object.entries(proposal.validation_errors ?? {})) {
        if (!isUnsafeObjectKey(key) && Array.isArray(msgs) && msgs.length > 0) {
            merged[key] = [...msgs]
        }
    }
    return merged
}

function extractNonDefaultQuickCreateValues(
    fields: readonly ActionFieldSchema[],
    rawExisting: Record<string, unknown>,
): Record<string, unknown> {
    const defaultValues = buildInitialFieldValues(fields)
    const allowedFieldNames = new Set(fields.map((field) => field.name))
    const existingValues: Record<string, unknown> = {}

    for (const [key, val] of Object.entries(rawExisting)) {
        if (isUnsafeObjectKey(key) || !allowedFieldNames.has(key)) {
            continue
        }
        if (val === undefined || val === null || val === '') {
            continue
        }
        if (Object.hasOwn(defaultValues, key) && val === defaultValues[key]) {
            continue
        }
        existingValues[key] = val
    }

    return existingValues
}

function countExtractedQuickCreateFields(
    proposal: AiQuickCreateProposalResponse | null,
): number {
    if (!proposal) {
        return 0
    }
    return Object.values(proposal.fields).filter(
        (entry) => entry.status === 'filled' || entry.status === 'needs_review',
    ).length
}

const DATE_PAGINATED_VIEW_KEYS = new Set(['calendar', 'timeline', 'gantt'])
const DATE_PAGINATED_COMPONENTS = new Set([
    'tabula:view-calendar',
    'tabula:view-timeline',
    'tabula:view-gantt',
])

export function isViewModeDatePaginated(
    schema: Pick<TableSchema, 'view_modes'>,
    modeKey: string | null | undefined,
): boolean {
    const resolvedKey =
        modeKey && modeKey !== ''
            ? modeKey
            : schema.view_modes.find((mode) => mode.default)?.key ??
              schema.view_modes[0]?.key ??
              'table'

    const matched = schema.view_modes.find((mode) => mode.key === resolvedKey)
    if (matched?.date_paginated === false || matched?.props?.['date_paginated'] === false) {
        return false
    }
    if (matched?.date_paginated === true || matched?.props?.['date_paginated'] === true) {
        return true
    }

    return (
        DATE_PAGINATED_VIEW_KEYS.has(resolvedKey) ||
        (matched?.component !== undefined && DATE_PAGINATED_COMPONENTS.has(matched.component))
    )
}

const SAFE_SNAPSHOT_ID_RE = /^[A-Za-z0-9_-]{8,64}$/
const UNSAFE_SNAPSHOT_URL_CHARS =
    /[\u0000-\u001F\u007F\u202A-\u202E\u2066-\u2069\s\\<>"'`|]/

function validateSnapshotResponseUrl(
    rawUrl: unknown,
    urlParamPrefix: string | null | undefined,
): string | null {
    if (typeof rawUrl !== 'string' || rawUrl === '' || UNSAFE_SNAPSHOT_URL_CHARS.test(rawUrl)) {
        return null
    }
    if (rawUrl.startsWith('//') || rawUrl.startsWith('/\\') || !isSameOriginSafeUrl(rawUrl)) {
        return null
    }
    try {
        const base =
            typeof window !== 'undefined' &&
            window.location &&
            window.location.origin &&
            window.location.origin !== 'null'
                ? window.location.href
                : 'https://placeholder.local/'
        const resolved = new URL(rawUrl, base)
        if (resolved.username !== '' || resolved.password !== '') {
            return null
        }
        const prefix = urlParamPrefix?.trim()
        const paramVal =
            (prefix ? resolved.searchParams.get(`${prefix}[snapshot]`) : null) ??
            resolved.searchParams.get('snapshot')
        if (!paramVal || !SAFE_SNAPSHOT_ID_RE.test(paramVal)) {
            return null
        }
        return rawUrl
    } catch {
        return null
    }
}

function buildProposalChipKey(chip: Pick<AiProposedChip, 'type' | 'key'>): string {
    return `${chip.type}:${chip.key}`
}

function dedupeValidKeys(
    keys: readonly unknown[],
    colByKey: ReadonlyMap<string, ColumnSchema>,
    predicate?: (col: ColumnSchema) => boolean,
): string[] {
    const result: string[] = []
    const seen = new Set<string>()
    for (const entry of keys) {
        if (typeof entry !== 'string' || !isSafePreferenceKey(entry) || seen.has(entry)) {
            continue
        }
        const col = colByKey.get(entry)
        if (!col || (predicate && !predicate(col))) {
            continue
        }
        seen.add(entry)
        result.push(entry)
    }
    return result
}

function mergeWithLockedColumns(
    reorderedUnlocked: readonly string[],
    baseOrder: readonly string[],
    lockedIndices: ReadonlyMap<number, string>,
    schemaKeys: readonly string[],
): string[] {
    const reordered: string[] = []
    let unlockedCursor = 0
    for (let idx = 0; idx < baseOrder.length; idx++) {
        const lockedKey = lockedIndices.get(idx)
        if (lockedKey !== undefined) {
            reordered.push(lockedKey)
        } else {
            const nextUnlocked = reorderedUnlocked[unlockedCursor++]
            if (nextUnlocked !== undefined) {
                reordered.push(nextUnlocked)
            }
        }
    }
    while (unlockedCursor < reorderedUnlocked.length) {
        const nextUnlocked = reorderedUnlocked[unlockedCursor++]
        if (nextUnlocked !== undefined) {
            reordered.push(nextUnlocked)
        }
    }
    return mergeColumnOrder(reordered, schemaKeys)
}

/** Returns true when at least one non-excluded query field remains in `patch`. */
function hasPatchQueryFields(
    patch: AiQueryPatch,
    excluded: ReadonlySet<string>,
    schema?: Pick<TableSchema, 'view_modes'>,
    currentMode?: string,
): boolean {
    if (patch.search !== undefined && !excluded.has('search:search')) {
        return true
    }
    if (
        patch.filters !== undefined &&
        Object.keys(patch.filters).some((key) => !excluded.has(`filter:${key}`))
    ) {
        return true
    }
    if (
        patch.sort !== undefined &&
        (patch.sort.length === 0 || patch.sort.some((c) => !excluded.has(`sort:${c.column}`)))
    ) {
        return true
    }
    if (patch.tab !== undefined && !(patch.tab !== null && excluded.has(`tab:${patch.tab}`))) {
        return true
    }
    if (
        patch.filter_presets !== undefined &&
        (patch.filter_presets.length === 0 ||
            patch.filter_presets.some((presetKey) => !excluded.has(`preset:${presetKey}`)))
    ) {
        return true
    }
    if (
        patch.group_by !== undefined &&
        !(patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`))
    ) {
        return true
    }
    const modeExcluded = patch.mode !== undefined && excluded.has(`mode:${patch.mode}`)
    if (patch.mode !== undefined && !modeExcluded) {
        return true
    }
    if (patch.per_page !== undefined && !modeExcluded) {
        return true
    }
    const currentModeIsDatePaginated = schema
        ? isViewModeDatePaginated(schema, currentMode)
        : true
    if (
        (patch.date_start !== undefined ||
            patch.date_end !== undefined ||
            patch.date_period !== undefined) &&
        !excluded.has('date_window:date_window') &&
        !(modeExcluded && !currentModeIsDatePaginated)
    ) {
        return true
    }
    if (patch.view_options !== undefined && !modeExcluded) {
        const sanitized = sanitizeViewOptions(patch.view_options)
        if (sanitized && Object.keys(sanitized).some((k) => !excluded.has(`view_option:${k}`))) {
            return true
        }
    }
    return false
}

function filterEnabledUiPatch(
    rawPatch: AiUiPatch | null | undefined,
    allowVisibility: boolean,
    allowLayout: boolean,
): AiUiPatch | null {
    if (!rawPatch || (!allowVisibility && !allowLayout)) {
        return null
    }
    if (allowVisibility && allowLayout) {
        return rawPatch
    }
    const filtered: AiUiPatch = {}
    if (allowVisibility) {
        if (rawPatch.show_columns !== undefined) filtered.show_columns = rawPatch.show_columns
        if (rawPatch.hide_columns !== undefined) filtered.hide_columns = rawPatch.hide_columns
        if (rawPatch.visible_columns !== undefined) filtered.visible_columns = rawPatch.visible_columns
        if (rawPatch.column_set !== undefined) filtered.column_set = rawPatch.column_set
    }
    if (allowLayout) {
        if (rawPatch.column_order !== undefined) filtered.column_order = rawPatch.column_order
        if (rawPatch.move_columns_first !== undefined) filtered.move_columns_first = rawPatch.move_columns_first
        if (rawPatch.move_columns_last !== undefined) filtered.move_columns_last = rawPatch.move_columns_last
        if (rawPatch.pin_left !== undefined) filtered.pin_left = rawPatch.pin_left
        if (rawPatch.pin_right !== undefined) filtered.pin_right = rawPatch.pin_right
        if (rawPatch.unpin_columns !== undefined) filtered.unpin_columns = rawPatch.unpin_columns
        if (rawPatch.density !== undefined) filtered.density = rawPatch.density
        if (rawPatch.wrap !== undefined) filtered.wrap = rawPatch.wrap
        if (rawPatch.column_wrap !== undefined) filtered.column_wrap = rawPatch.column_wrap
        if (rawPatch.column_widths !== undefined) filtered.column_widths = rawPatch.column_widths
        if (rawPatch.reset_layout !== undefined) filtered.reset_layout = rawPatch.reset_layout
    }
    return filtered
}

function capturePreviousUiSnapshot(
    currentUiSnapshot: AiUiSnapshot,
    nextUiSnapshot: AiUiSnapshot,
): AiUiSnapshot {
    const prev: AiUiSnapshot = {}
    if (nextUiSnapshot.columnVisibility !== undefined) {
        prev.columnVisibility = { ...(currentUiSnapshot.columnVisibility ?? {}) }
    }
    if (nextUiSnapshot.columnOrder !== undefined) {
        prev.columnOrder = [...(currentUiSnapshot.columnOrder ?? [])]
    }
    if (nextUiSnapshot.columnPinning !== undefined) {
        prev.columnPinning = {
            start: [...(currentUiSnapshot.columnPinning?.start ?? [])],
            end: [...(currentUiSnapshot.columnPinning?.end ?? [])],
        }
    }
    if (nextUiSnapshot.columnWidths !== undefined) {
        prev.columnWidths = { ...(currentUiSnapshot.columnWidths ?? {}) }
    }
    if (nextUiSnapshot.density !== undefined) {
        prev.density = currentUiSnapshot.density
    }
    if (nextUiSnapshot.wrapMode !== undefined) {
        prev.wrapMode = currentUiSnapshot.wrapMode
    }
    if (nextUiSnapshot.columnWrapModes !== undefined) {
        prev.columnWrapModes = { ...(currentUiSnapshot.columnWrapModes ?? {}) }
    }
    return prev
}

/** Resolves an AI ui_patch into a safe, capability-gated AiUiSnapshot with zero lost or non-pinnable/locked violations. */
export function buildAppliedUiSnapshot(
    uiPatch: AiUiPatch | null | undefined,
    currentSnapshot: AiUiSnapshot,
    schema: TableSchema,
    excluded: ReadonlySet<string>,
): AiUiSnapshot | null {
    if (!uiPatch) {
        return null
    }

    const caps = schema.capabilities
    const safeColumns = schema.columns.filter((c) => isSafePreferenceKey(c.key))
    const colByKey = new Map(safeColumns.map((c) => [c.key, c]))
    const schemaKeys = safeColumns.map((c) => c.key)
    const isOrderable = (col: ColumnSchema): boolean => col.meta?.['locked'] !== true
    const isPinnable = (col: ColumnSchema): boolean => col.pinnable === true
    const isToggleable = (col: ColumnSchema): boolean => col.toggleable === true

    const activeColumnSetKey =
        caps.column_visibility &&
        typeof uiPatch.column_set === 'string' &&
        uiPatch.column_set !== '' &&
        isSafePreferenceKey(uiPatch.column_set) &&
        !excluded.has(`column_set:${uiPatch.column_set}`)
            ? uiPatch.column_set
            : undefined
    const matchedColumnSet = activeColumnSetKey
        ? schema.column_sets.find((s) => s.key === activeColumnSetKey)
        : undefined
    const activeVisibleColumns =
        caps.column_visibility &&
        !matchedColumnSet &&
        Array.isArray(uiPatch.visible_columns) &&
        uiPatch.visible_columns.length > 0 &&
        !excluded.has('visible_columns:visible_columns')
            ? dedupeValidKeys(uiPatch.visible_columns, colByKey)
            : []
    const activeShow =
        caps.column_visibility && Array.isArray(uiPatch.show_columns)
            ? dedupeValidKeys(
                  uiPatch.show_columns.filter(
                      (k) => typeof k === 'string' && !excluded.has(`show_column:${k}`),
                  ),
                  colByKey,
                  isToggleable,
              )
            : []
    const activeHide =
        caps.column_visibility && Array.isArray(uiPatch.hide_columns)
            ? dedupeValidKeys(
                  uiPatch.hide_columns.filter(
                      (k) => typeof k === 'string' && !excluded.has(`hide_column:${k}`),
                  ),
                  colByKey,
                  isToggleable,
              )
            : []

    const hasAnyLayoutCap =
        caps.column_ordering ||
        caps.column_pinning ||
        caps.density_toggle ||
        caps.wrap_toggle !== false ||
        Boolean(caps.ai_column_resize)

    const activeResetLayout =
        hasAnyLayoutCap &&
        uiPatch.reset_layout === true &&
        !excluded.has('reset_layout:reset_layout')

    const validColumnOrder =
        caps.column_ordering &&
        Array.isArray(uiPatch.column_order) &&
        uiPatch.column_order.length > 0 &&
        !excluded.has('column_order:column_order')
            ? dedupeValidKeys(uiPatch.column_order, colByKey, isOrderable)
            : []
    const hasActiveColumnOrder = validColumnOrder.length > 0
    const validMoveFirst =
        caps.column_ordering &&
        !hasActiveColumnOrder &&
        Array.isArray(uiPatch.move_columns_first) &&
        uiPatch.move_columns_first.length > 0 &&
        !excluded.has('move_columns_first:move_columns_first')
            ? dedupeValidKeys(uiPatch.move_columns_first, colByKey, isOrderable)
            : []
    const validMoveLast =
        caps.column_ordering &&
        !hasActiveColumnOrder &&
        Array.isArray(uiPatch.move_columns_last) &&
        uiPatch.move_columns_last.length > 0 &&
        !excluded.has('move_columns_last:move_columns_last')
            ? dedupeValidKeys(uiPatch.move_columns_last, colByKey, isOrderable)
            : []

    const activePinLeft =
        caps.column_pinning && Array.isArray(uiPatch.pin_left)
            ? dedupeValidKeys(
                  uiPatch.pin_left.filter(
                      (k) => typeof k === 'string' && !excluded.has(`pin_left:${k}`),
                  ),
                  colByKey,
                  isPinnable,
              )
            : []
    const activePinRight =
        caps.column_pinning && Array.isArray(uiPatch.pin_right)
            ? dedupeValidKeys(
                  uiPatch.pin_right.filter(
                      (k) => typeof k === 'string' && !excluded.has(`pin_right:${k}`),
                  ),
                  colByKey,
                  isPinnable,
              )
            : []
    const activeUnpin =
        caps.column_pinning && Array.isArray(uiPatch.unpin_columns)
            ? dedupeValidKeys(
                  uiPatch.unpin_columns.filter(
                      (k) => typeof k === 'string' && !excluded.has(`unpin_column:${k}`),
                  ),
                  colByKey,
                  isPinnable,
              )
            : []

    const activeDensity =
        caps.density_toggle &&
        typeof uiPatch.density === 'string' &&
        VALID_DENSITIES.has(uiPatch.density) &&
        !excluded.has(`density:${uiPatch.density}`)
            ? (uiPatch.density as TableDensity)
            : undefined

    const activeWrap =
        caps.wrap_toggle !== false &&
        typeof uiPatch.wrap === 'string' &&
        VALID_WRAP_MODES.has(uiPatch.wrap) &&
        !excluded.has(`wrap:${uiPatch.wrap}`)
            ? (uiPatch.wrap as WrapMode)
            : undefined

    const activeColumnWrap: Array<[string, WrapMode]> = []
    if (caps.wrap_toggle !== false && isPlainRecord(uiPatch.column_wrap)) {
        for (const [k, mode] of Object.entries(uiPatch.column_wrap)) {
            if (
                isSafePreferenceKey(k) &&
                colByKey.has(k) &&
                typeof mode === 'string' &&
                VALID_WRAP_MODES.has(mode) &&
                !excluded.has(`column_wrap:${k}`)
            ) {
                activeColumnWrap.push([k, mode as WrapMode])
            }
        }
    }

    const activeWidths: Array<[string, number]> = []
    if (caps.ai_column_resize && isPlainRecord(uiPatch.column_widths) && !excluded.has('columns_widths:columns.widths')) {
        for (const [key, width] of Object.entries(uiPatch.column_widths)) {
            const col = colByKey.get(key)
            if (
                isSafePreferenceKey(key) &&
                col !== undefined &&
                col.resizable !== false &&
                typeof width === 'number' &&
                Number.isFinite(width) &&
                width > 0
            ) {
                activeWidths.push([key, width])
            }
        }
    }

    const hasVisibilityOp = Boolean(
        matchedColumnSet ||
            activeVisibleColumns.length > 0 ||
            activeShow.length > 0 ||
            activeHide.length > 0,
    )
    const hasOrderingOp =
        validColumnOrder.length > 0 || validMoveFirst.length > 0 || validMoveLast.length > 0
    const hasPinningOp =
        activePinLeft.length > 0 || activePinRight.length > 0 || activeUnpin.length > 0
    const hasDensityOp = activeDensity !== undefined
    const hasWrapOp = activeWrap !== undefined
    const hasColumnWrapOp = activeColumnWrap.length > 0
    const hasWidthsOp = activeWidths.length > 0

    if (
        !activeResetLayout &&
        !hasVisibilityOp &&
        !hasOrderingOp &&
        !hasPinningOp &&
        !hasDensityOp &&
        !hasWrapOp &&
        !hasColumnWrapOp &&
        !hasWidthsOp
    ) {
        return null
    }

    const defaults = buildSchemaDefaultColumnState(schema)

    let nextOrder: ColumnOrderState =
        activeResetLayout && caps.column_ordering
            ? [...defaults.order]
            : [...(currentSnapshot.columnOrder ?? defaults.order)]
    let nextPinning: ColumnPinningState =
        activeResetLayout && caps.column_pinning
            ? { start: [...defaults.pinning.start], end: [...defaults.pinning.end] }
            : {
                  start: [...(currentSnapshot.columnPinning?.start ?? defaults.pinning.start)],
                  end: [...(currentSnapshot.columnPinning?.end ?? defaults.pinning.end)],
              }
    let nextDensity: TableDensity =
        activeResetLayout && caps.density_toggle
            ? defaults.density
            : (currentSnapshot.density ?? defaults.density)
    let nextWrapMode: WrapMode =
        activeResetLayout && caps.wrap_toggle !== false
            ? defaults.wrapMode
            : (currentSnapshot.wrapMode ?? defaults.wrapMode)
    const nextColumnWrapModes: Record<string, WrapMode> =
        activeResetLayout && caps.wrap_toggle !== false
            ? {}
            : { ...(currentSnapshot.columnWrapModes ?? {}) }
    const nextColumnWidths: Record<string, number> =
        activeResetLayout && caps.ai_column_resize
            ? {}
            : { ...(currentSnapshot.columnWidths ?? {}) }

    let mutatedVisibility = false
    let mutatedOrder = activeResetLayout && caps.column_ordering
    let mutatedPinning = activeResetLayout && caps.column_pinning
    let mutatedDensity = activeResetLayout && caps.density_toggle
    let mutatedWrapMode = activeResetLayout && caps.wrap_toggle !== false
    let mutatedColumnWrapModes = activeResetLayout && caps.wrap_toggle !== false
    let mutatedWidths = Boolean(activeResetLayout && caps.ai_column_resize)

    const nextVisibility: ColumnVisibilityState = {}
    if (hasVisibilityOp) {
        for (const col of safeColumns) {
            const existing = currentSnapshot.columnVisibility?.[col.key]
            nextVisibility[col.key] = existing !== undefined ? Boolean(existing) : !col.hidden_by_default
        }

        let matchedColumnSetOrder: ColumnOrderState | null = null
        if (matchedColumnSet) {
            const targetSet = new Set(matchedColumnSet.columns)
            for (const col of safeColumns) {
                nextVisibility[col.key] =
                    targetSet.has(col.key) || (!col.toggleable && !col.hidden_by_default)
            }
            matchedColumnSetOrder = mergeColumnOrder(matchedColumnSet.columns, schemaKeys)
        } else if (activeVisibleColumns.length > 0) {
            const visibleSet = new Set(activeVisibleColumns)
            for (const col of safeColumns) {
                nextVisibility[col.key] =
                    visibleSet.has(col.key) || (!col.toggleable && !col.hidden_by_default)
            }
        }

        // Apply hide before show so show_columns wins on conflicting keys.
        for (const key of activeHide) {
            if (colByKey.get(key)?.toggleable === true) {
                nextVisibility[key] = false
            }
        }
        for (const key of activeShow) {
            if (colByKey.get(key)?.toggleable === true) {
                nextVisibility[key] = true
            }
        }

        for (const col of safeColumns) {
            if (!col.toggleable && !col.hidden_by_default) {
                nextVisibility[col.key] = true
            }
        }

        const visibleCount = safeColumns.filter((c) => nextVisibility[c.key] !== false).length
        if (visibleCount > 0) {
            mutatedVisibility = true
            if (matchedColumnSetOrder !== null) {
                nextOrder = matchedColumnSetOrder
                mutatedOrder = true
            }
        }
    }

    if (hasOrderingOp) {
        const baseOrder = mergeColumnOrder(nextOrder, schemaKeys)
        const lockedIndices = new Map<number, string>()
        const unlockedBaseOrder: string[] = []
        baseOrder.forEach((key, idx) => {
            if (colByKey.get(key)?.meta?.['locked'] === true) {
                lockedIndices.set(idx, key)
            } else {
                unlockedBaseOrder.push(key)
            }
        })

        let reorderedUnlocked = unlockedBaseOrder
        if (validColumnOrder.length > 0) {
            reorderedUnlocked = mergeColumnOrder(validColumnOrder, unlockedBaseOrder)
        } else {
            const firstSet = new Set(validMoveFirst)
            const lastFiltered = validMoveLast.filter((k) => !firstSet.has(k))
            const lastSet = new Set(lastFiltered)
            const middle = unlockedBaseOrder.filter((k) => !firstSet.has(k) && !lastSet.has(k))
            reorderedUnlocked = [...validMoveFirst, ...middle, ...lastFiltered]
        }

        nextOrder = mergeWithLockedColumns(reorderedUnlocked, baseOrder, lockedIndices, schemaKeys)
        mutatedOrder = true
    }

    if (hasPinningOp) {
        const startFiltered = nextPinning.start.filter((k) => colByKey.get(k)?.pinnable === true)
        const endFiltered = nextPinning.end.filter((k) => colByKey.get(k)?.pinnable === true)
        const removed = new Set([...activeUnpin, ...activePinLeft, ...activePinRight])
        const start = startFiltered.filter((k) => !removed.has(k))
        const end = endFiltered.filter((k) => !removed.has(k))

        for (const key of activePinLeft) {
            if (!start.includes(key)) {
                start.push(key)
            }
        }
        const startSet = new Set(start)
        for (const key of activePinRight) {
            if (!startSet.has(key) && !end.includes(key)) {
                end.push(key)
            }
        }

        nextPinning = { start, end }
        mutatedPinning = true
    }

    if (activeDensity !== undefined) {
        nextDensity = activeDensity
        mutatedDensity = true
    }

    if (activeWrap !== undefined) {
        nextWrapMode = activeWrap
        mutatedWrapMode = true
    }

    if (activeColumnWrap.length > 0) {
        for (const [key, mode] of activeColumnWrap) {
            nextColumnWrapModes[key] = mode
        }
        mutatedColumnWrapModes = true
    }

    if (activeWidths.length > 0) {
        for (const [key, width] of activeWidths) {
            const col = colByKey.get(key)!
            const min = parseNumericPx(col.min_width) ?? 40
            const max = parseNumericPx(col.max_width) ?? 1200
            nextColumnWidths[key] = Math.min(Math.max(width, min), Math.max(min, max))
        }
        mutatedWidths = true
    }

    const result: AiUiSnapshot = {}
    if (mutatedVisibility) {
        result.columnVisibility = nextVisibility
    }
    if (mutatedOrder) {
        result.columnOrder = nextOrder
    }
    if (mutatedPinning) {
        result.columnPinning = nextPinning
    }
    if (mutatedDensity) {
        result.density = nextDensity
    }
    if (mutatedWrapMode) {
        result.wrapMode = nextWrapMode
    }
    if (mutatedColumnWrapModes) {
        result.columnWrapModes = nextColumnWrapModes
    }
    if (mutatedWidths) {
        result.columnWidths = nextColumnWidths
    }

    return Object.keys(result).length > 0 ? result : null
}

function hasActiveProposalQueryChanges<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    currentProposal: AiQueryProposalResponse<TCells> | null,
    excludedChips: ReadonlySet<string>,
    schema?: Pick<TableSchema, 'view_modes'>,
    currentMode?: string,
): boolean {
    if (!currentProposal) {
        return false
    }
    return hasPatchQueryFields(currentProposal.patch, excludedChips, schema, currentMode)
}

function getIncludedCompareRows<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    currentProposal: AiQueryProposalResponse<TCells> | null,
    excludedRowKeys: ReadonlySet<string>,
): AiCompareRowsPreviewRow<TCells>[] {
    const compareProposal = currentProposal?.compare_rows ?? null
    if (!compareProposal || compareProposal.status !== 'ready') {
        return []
    }
    return compareProposal.rows.filter((item) => !excludedRowKeys.has(item.key))
}

function isActionFieldValueMissing(field: ActionFieldSchema, value: unknown): boolean {
    if (field.type === 'checkbox') {
        return value !== true && value !== 1 && value !== '1' && value !== 'true'
    }
    if (value === null || value === undefined) {
        return true
    }
    if (Array.isArray(value)) {
        return value.length === 0
    }
    return String(value).trim() === ''
}

function buildProposalInputValues(proposal: AiActionProposalResponse): Record<string, unknown> {
    const base = buildInitialFieldValues(proposal.fields)
    for (const [key, value] of Object.entries(proposal.input_values ?? {})) {
        if (value !== undefined) {
            base[key] = value
        }
    }
    return base
}

function buildProposalCheckedFields(proposal: AiActionProposalResponse): Record<string, boolean> {
    const checked: Record<string, boolean> = {}
    if (proposal.is_bulk_edit) {
        for (const field of proposal.fields) {
            checked[field.name] = proposal.checked_fields.includes(field.name)
        }
    }
    return checked
}

const AI_ACTION_ERROR_TRANSLATIONS: Record<string, string> = {
    ai_action_not_allowed: 'ai.actions.errors.ai_action_not_allowed',
    ai_action_expired: 'ai.actions.errors.ai_action_expired',
    invalid_ai_action_token: 'ai.actions.errors.invalid_ai_action_token',
    ai_action_blocked: 'ai.actions.errors.ai_action_blocked',
    affected_items_capped: 'ai.actions.errors.affected_items_capped',
    preview_stale: 'ai.actions.errors.preview_stale',
    row_locked: 'ai.actions.errors.row_locked',
}

function cloneFormattingRules(
    rules: readonly ConditionalFormattingRule[],
): ConditionalFormattingRule[] {
    return JSON.parse(JSON.stringify(rules)) as ConditionalFormattingRule[]
}

function clonePlainValue<T>(value: T): T {
    if (Array.isArray(value)) {
        return value.map((item) => clonePlainValue(item)) as unknown as T
    }
    if (value !== null && typeof value === 'object') {
        const copy: Record<string, unknown> = {}
        for (const [key, entry] of Object.entries(value)) {
            if (!isUnsafeObjectKey(key) && entry !== undefined) {
                copy[key] = clonePlainValue(entry)
            }
        }
        return copy as T
    }
    return value
}

export function buildClarificationChoiceKey(question: string, optionId: string): string {
    return `${question}::${optionId}`
}

/** Exported for unit tests. Shallow filters merge; allowlisted TableQueryState keys only; prototype keys ignored. */
export function mergeClarificationState(
    base: TableQueryState,
    override: AiClarificationStateOverride,
): TableQueryState {
    const next = cloneQueryState(base)
    if (!isPlainRecord(override)) {
        return next
    }

    if (typeof override.page === 'number' && Number.isFinite(override.page)) {
        next.page = override.page
    }
    if (override.cursor === null || typeof override.cursor === 'string') {
        next.cursor = override.cursor
    }
    if (typeof override.per_page === 'number' && Number.isFinite(override.per_page)) {
        next.per_page = override.per_page
    }
    if (Array.isArray(override.sort)) {
        next.sort = override.sort.map((clause) => ({ ...clause }))
    }
    if (override.search !== undefined) {
        next.search = override.search === null ? '' : String(override.search)
    }
    if (override.filters !== undefined && isPlainRecord(override.filters)) {
        const mergedFilters: Record<string, FilterValue> = { ...next.filters }
        for (const [fKey, fVal] of Object.entries(override.filters)) {
            if (isUnsafeObjectKey(fKey) || fVal === undefined) {
                continue
            }
            if (fVal === null || isEmptyFilterValue(fVal)) {
                delete mergedFilters[fKey]
            } else {
                mergedFilters[fKey] = clonePlainValue(fVal) as FilterValue
            }
        }
        next.filters = cleanFilterMap(mergedFilters)
    }
    if (override.tab === null || typeof override.tab === 'string') {
        next.tab = override.tab
    }
    if (Array.isArray(override.filter_presets)) {
        next.filter_presets = [...override.filter_presets]
    }
    if (override.group_by === null || typeof override.group_by === 'string') {
        next.group_by = override.group_by
    }
    if (override.view === null || typeof override.view === 'string') {
        next.view = override.view
    }
    if (typeof override.mode === 'string') {
        next.mode = override.mode
    }
    if (typeof override.now === 'string') {
        next.now = override.now
    }
    if (typeof override.timezone === 'string') {
        next.timezone = override.timezone
    }
    if (override.date_start === null || typeof override.date_start === 'string') {
        next.date_start = override.date_start
    }
    if (override.date_end === null || typeof override.date_end === 'string') {
        next.date_end = override.date_end
    }
    if (override.date_period !== undefined) {
        next.date_period = override.date_period
    }
    if (override.view_options !== undefined) {
        const sanitized = sanitizeViewOptions(
            isPlainRecord(override.view_options) ? override.view_options : undefined,
        )
        if (sanitized !== undefined) {
            next.view_options = sanitized
        } else {
            delete next.view_options
        }
    }

    return next
}

function cloneSavedViewColumns(
    columns: SavedViewStateSchema['columns'],
): NonNullable<SavedViewStateSchema['columns']> {
    if (!columns) {
        return {}
    }
    return {
        ...(columns.visible !== undefined ? { visible: [...columns.visible] } : {}),
        ...(columns.order !== undefined ? { order: [...columns.order] } : {}),
        ...(columns.pinned !== undefined
            ? {
                  pinned: {
                      left: [...columns.pinned.left],
                      right: [...columns.pinned.right],
                  },
              }
            : {}),
        ...(columns.widths !== undefined ? { widths: { ...columns.widths } } : {}),
    }
}

function cloneSavedViewState(state: SavedViewStateSchema): SavedViewStateSchema {
    return {
        ...(state.filters !== undefined
            ? { filters: clonePlainValue(state.filters) }
            : {}),
        ...(state.search !== undefined ? { search: state.search } : {}),
        ...(state.sort !== undefined
            ? { sort: state.sort.map((clause) => ({ ...clause })) }
            : {}),
        ...(state.per_page !== undefined ? { per_page: state.per_page } : {}),
        ...(state.tab !== undefined ? { tab: state.tab } : {}),
        ...(state.filter_presets !== undefined
            ? { filter_presets: [...state.filter_presets] }
            : {}),
        ...(state.group_by !== undefined ? { group_by: state.group_by } : {}),
        ...(state.mode !== undefined ? { mode: state.mode } : {}),
        ...(state.columns !== undefined
            ? { columns: cloneSavedViewColumns(state.columns) }
            : {}),
        ...(state.formatting_rules !== undefined
            ? { formatting_rules: state.formatting_rules.map(stripTransientFormattingRule) }
            : {}),
    }
}

function buildFallbackViewState(queryState: TableQueryState): SavedViewStateSchema {
    return {
        filters: cleanFilterMap(clonePlainValue(queryState.filters)),
        search: queryState.search,
        sort: queryState.sort.map((clause) => ({ ...clause })),
        per_page: queryState.per_page,
        tab: queryState.tab,
        filter_presets: [...queryState.filter_presets],
        group_by: queryState.group_by,
        mode: queryState.mode,
    }
}

function buildEffectiveSavedViewState(
    proposal: AiSavedViewProposalResponse,
    baseState: SavedViewStateSchema,
    excluded: ReadonlySet<string>,
): SavedViewStateSchema {
    const next = cloneSavedViewState(proposal.proposed_state)
    if (excluded.size === 0) {
        return next
    }

    if (excluded.has('search:search')) {
        if (baseState.search !== undefined) {
            next.search = baseState.search
        } else {
            delete next.search
        }
    }

    const excludedFilterChips = proposal.applied_chips.filter(
        (chip) => chip.type === 'filter' && excluded.has(buildProposalChipKey(chip)),
    )
    if (excludedFilterChips.length > 0) {
        const nextFilters: Record<string, FilterValue> = { ...(next.filters ?? {}) }
        for (const chip of excludedFilterChips) {
            if (
                baseState.filters !== undefined &&
                Object.hasOwn(baseState.filters, chip.key) &&
                baseState.filters[chip.key] !== undefined
            ) {
                nextFilters[chip.key] = clonePlainValue(baseState.filters[chip.key]) as FilterValue
            } else {
                delete nextFilters[chip.key]
            }
        }
        next.filters = cleanFilterMap(nextFilters)
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'sort' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        const keptSorts = (next.sort ?? []).filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0) {
            next.sort = keptSorts.map((clause) => ({ ...clause }))
        } else if (baseState.sort !== undefined) {
            next.sort = baseState.sort.map((clause) => ({ ...clause }))
        } else {
            next.sort = []
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'tab' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.tab !== undefined) {
            next.tab = baseState.tab
        } else {
            delete next.tab
        }
    }

    const excludedPresetKeys = new Set(
        proposal.applied_chips
            .filter((chip) => chip.type === 'preset' && excluded.has(buildProposalChipKey(chip)))
            .map((chip) => chip.key),
    )
    if (excludedPresetKeys.size > 0) {
        const remaining = (next.filter_presets ?? []).filter(
            (key) => !excludedPresetKeys.has(key),
        )
        if (remaining.length > 0) {
            next.filter_presets = remaining
        } else if (baseState.filter_presets !== undefined) {
            next.filter_presets = [...baseState.filter_presets]
        } else {
            next.filter_presets = []
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'group_by' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.group_by !== undefined) {
            next.group_by = baseState.group_by
        } else {
            delete next.group_by
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'mode' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.mode !== undefined) {
            next.mode = baseState.mode
        } else {
            delete next.mode
        }
    }

    if (excluded.has('per_page:per_page')) {
        if (baseState.per_page !== undefined) {
            next.per_page = baseState.per_page
        } else {
            delete next.per_page
        }
    }

    if (excluded.has('columns_visible:columns.visible')) {
        if (baseState.columns?.visible !== undefined) {
            next.columns = { ...(next.columns ?? {}), visible: [...baseState.columns.visible] }
        } else if (next.columns) {
            delete next.columns.visible
        }
    }

    if (excluded.has('columns_order:columns.order')) {
        if (baseState.columns?.order !== undefined) {
            next.columns = { ...(next.columns ?? {}), order: [...baseState.columns.order] }
        } else if (next.columns) {
            delete next.columns.order
        }
    }

    if (excluded.has('columns_pinned:columns.pinned')) {
        if (baseState.columns?.pinned !== undefined) {
            next.columns = {
                ...(next.columns ?? {}),
                pinned: {
                    left: [...baseState.columns.pinned.left],
                    right: [...baseState.columns.pinned.right],
                },
            }
        } else if (next.columns) {
            delete next.columns.pinned
        }
    } else {
        if (excluded.has('columns_pinned:columns.pinned.left')) {
            if (baseState.columns?.pinned?.left !== undefined) {
                next.columns = {
                    ...(next.columns ?? {}),
                    pinned: {
                        left: [...baseState.columns.pinned.left],
                        right: [...(next.columns?.pinned?.right ?? [])],
                    },
                }
            } else if (next.columns?.pinned) {
                next.columns = {
                    ...next.columns,
                    pinned: { left: [], right: [...next.columns.pinned.right] },
                }
            }
        }
        if (excluded.has('columns_pinned:columns.pinned.right')) {
            if (baseState.columns?.pinned?.right !== undefined) {
                next.columns = {
                    ...(next.columns ?? {}),
                    pinned: {
                        left: [...(next.columns?.pinned?.left ?? [])],
                        right: [...baseState.columns.pinned.right],
                    },
                }
            } else if (next.columns?.pinned) {
                next.columns = {
                    ...next.columns,
                    pinned: { left: [...next.columns.pinned.left], right: [] },
                }
            }
        }
    }

    if (excluded.has('columns_widths:columns.widths')) {
        if (baseState.columns?.widths !== undefined) {
            next.columns = { ...(next.columns ?? {}), widths: { ...baseState.columns.widths } }
        } else if (next.columns) {
            delete next.columns.widths
        }
    }

    if (next.columns && Object.keys(next.columns).length === 0) {
        delete next.columns
    }

    if (excluded.has('formatting_rules:formatting_rules')) {
        if (baseState.formatting_rules !== undefined) {
            next.formatting_rules = baseState.formatting_rules.map(stripTransientFormattingRule)
        } else {
            delete next.formatting_rules
        }
    } else if (
        next.formatting_rules !== undefined &&
        (proposal.formatting_chips ?? []).some(
            (chip) => chip.type === 'formatting_rule' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        next.formatting_rules = next.formatting_rules
            .filter((rule) => !excluded.has(`formatting_rule:${rule.id}`))
            .map((rule, index) => ({ ...rule, priority: index }))
    }

    return next
}

export function findExcludedModeChip(
    chips: readonly AiProposedChip[],
    excluded: ReadonlySet<string>,
): AiProposedChip | null {
    return (
        chips.find((chip) => chip.type === 'mode' && excluded.has(buildProposalChipKey(chip))) ??
        null
    )
}

export function isProposalChipDisabledByExcludedMode(
    chip: AiProposedChip,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    if (!excludedModeChip) {
        return false
    }
    if (chip.type === 'view_option') {
        const optionMode = chip.meta?.mode
        return optionMode === undefined || optionMode === excludedModeChip.key
    }
    if (chip.type === 'date_window') {
        return !currentModeIsDatePaginated
    }
    return false
}

export function isProposalChipEffectivelyExcluded(
    chip: AiProposedChip,
    excluded: ReadonlySet<string>,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    return (
        excluded.has(buildProposalChipKey(chip)) ||
        isProposalChipDisabledByExcludedMode(chip, excludedModeChip, currentModeIsDatePaginated)
    )
}

function mergeFiltersPatch(
    patchFilters: Record<string, FilterValue>,
    baseFilters: Record<string, FilterValue>,
    excluded?: ReadonlySet<string>,
    fallbackFilters?: Record<string, FilterValue>,
): Record<string, FilterValue> {
    const nextFilters: Record<string, FilterValue> = { ...baseFilters }

    for (const [key, value] of Object.entries(patchFilters)) {
        if (excluded?.has(`filter:${key}`)) {
            if (fallbackFilters && key in fallbackFilters) {
                const prior = fallbackFilters[key]
                if (prior !== undefined) {
                    nextFilters[key] = prior
                }
            }
            continue
        }
        if (value === null || isEmptyFilterValue(value)) {
            delete nextFilters[key]
        } else {
            nextFilters[key] = value
        }
    }

    return cleanFilterMap(nextFilters)
}

function buildDiagnosticQueryPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
): Partial<TableQueryState> {
    const nextPatch: Partial<TableQueryState> = {
        page: 1,
        cursor: null,
    }

    if (patch.search !== undefined) {
        nextPatch.search = patch.search ?? ''
    }
    if (patch.filters !== undefined) {
        nextPatch.filters = mergeFiltersPatch(patch.filters, snapshot.filters)
    }
    if (patch.sort !== undefined) {
        nextPatch.sort = patch.sort.map((clause) => ({ ...clause }))
    }
    if (patch.tab !== undefined) {
        nextPatch.tab = patch.tab
    }
    if (patch.filter_presets !== undefined) {
        nextPatch.filter_presets = [...patch.filter_presets]
    }
    if (patch.group_by !== undefined) {
        nextPatch.group_by = patch.group_by
    }
    if (patch.mode !== undefined) {
        nextPatch.mode = patch.mode
    }
    if (patch.per_page !== undefined) {
        nextPatch.per_page = patch.per_page
    }
    if (patch.date_start !== undefined) {
        nextPatch.date_start = patch.date_start
    }
    if (patch.date_end !== undefined) {
        nextPatch.date_end = patch.date_end
    }
    if (patch.date_period !== undefined) {
        nextPatch.date_period = patch.date_period
    }

    return nextPatch
}

function hasNonEmptyQueryPatch(patch: AiQueryPatch): boolean {
    return (
        patch.search !== undefined ||
        (patch.filters !== undefined && Object.keys(patch.filters).length > 0) ||
        patch.sort !== undefined ||
        patch.tab !== undefined ||
        patch.filter_presets !== undefined ||
        patch.group_by !== undefined ||
        patch.mode !== undefined ||
        patch.per_page !== undefined ||
        patch.date_start !== undefined ||
        patch.date_end !== undefined ||
        patch.date_period !== undefined
    )
}

function toWireChartSpec(
    spec: AiChartProposalSpec,
    patch?: Partial<AiChartResolveRequestPayload['spec']>,
): AiChartResolveRequestPayload['spec'] {
    const baseChartType: AiChartType | 'pie' = spec.pie_style ? 'pie' : spec.chart_type
    const nextChartType = patch?.chart_type ?? baseChartType
    const nextDateBucket =
        patch && 'date_bucket' in patch ? (patch.date_bucket ?? null) : spec.date_bucket
    const nextSortDirection =
        nextDateBucket !== null ? 'asc' : (patch?.sort_direction ?? spec.sort_direction)

    return {
        chart_type: nextChartType,
        title: patch?.title ?? spec.title,
        x_column: patch?.x_column ?? spec.x_column,
        date_bucket: nextDateBucket,
        aggregate: patch?.aggregate ?? spec.aggregate,
        metric_column:
            patch && 'metric_column' in patch ? (patch.metric_column ?? null) : spec.metric_column,
        series_column:
            patch && 'series_column' in patch ? (patch.series_column ?? null) : spec.series_column,
        limit: patch?.limit ?? spec.limit,
        include_other: patch?.include_other ?? spec.include_other,
        sort_direction: nextSortDirection,
    }
}

function buildCandidateState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    currentProposal: AiQueryProposalResponse<TCells>,
    currentState: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    schema: TableSchema,
    stagedFilters: Record<string, FilterValue>,
): Partial<TableQueryState> {
    const base = cloneQueryState(currentState)
    const patch = buildAppliedPatch(
        currentProposal.patch,
        base,
        excluded,
        mergeMode,
        schema,
    )
    const mergedState: TableQueryState = {
        ...base,
        ...patch,
        filters: cleanFilterMap({
            ...(patch.filters ?? base.filters),
            ...stagedFilters,
        }),
    }
    return toNonPaginatedQueryState(mergedState)
}

function buildAppliedPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    schema: TableSchema,
): Partial<TableQueryState> {
    const defaultSort = schema.default_sort
    const defaultTab = schema.tabs[0]?.key ?? null
    const hasModePatch = patch.mode !== undefined
    const modeExcluded = hasModePatch && excluded.has(`mode:${patch.mode}`)
    const modeApplied = hasModePatch && !modeExcluded
    const effectiveMode = modeApplied && patch.mode !== undefined ? patch.mode : snapshot.mode
    const modeIsSwitching = modeApplied && patch.mode !== snapshot.mode
    const effectiveModeIsDatePaginated = isViewModeDatePaginated(schema, effectiveMode)

    const nextPatch: Partial<TableQueryState> =
        mergeMode === 'replace'
            ? {
                  search: '',
                  filters: {},
                  sort: defaultSort.map((clause) => ({ ...clause })),
                  tab: defaultTab,
                  filter_presets: [],
                  group_by: null,
                  ...(snapshot.date_start !== undefined ? { date_start: null } : {}),
                  ...(snapshot.date_end !== undefined ? { date_end: null } : {}),
                  ...(snapshot.date_period !== undefined ? { date_period: null } : {}),
                  ...(snapshot.view_options !== undefined && !modeExcluded
                      ? { view_options: {} }
                      : {}),
                  page: 1,
                  cursor: null,
              }
            : {
                  page: 1,
                  cursor: null,
              }

    if (patch.search !== undefined && !excluded.has('search:search')) {
        nextPatch.search = patch.search ?? ''
    } else if (mergeMode === 'replace' && excluded.has('search:search')) {
        nextPatch.search = snapshot.search
    }

    if (patch.filters !== undefined) {
        nextPatch.filters = mergeFiltersPatch(
            patch.filters,
            mergeMode === 'replace' ? {} : snapshot.filters,
            excluded,
            mergeMode === 'replace' ? snapshot.filters : undefined,
        )
    }

    if (patch.sort !== undefined) {
        const keptSorts = patch.sort.filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0 || patch.sort.length === 0) {
            nextPatch.sort = keptSorts.map((clause) => ({ ...clause }))
        } else if (mergeMode === 'replace') {
            nextPatch.sort = snapshot.sort.map((clause) => ({ ...clause }))
        }
    }

    if (patch.tab !== undefined) {
        const isTabExcluded = patch.tab !== null && excluded.has(`tab:${patch.tab}`)
        if (!isTabExcluded) {
            nextPatch.tab = patch.tab
        } else if (mergeMode === 'replace') {
            nextPatch.tab = snapshot.tab
        }
    }

    if (patch.filter_presets !== undefined) {
        const keptPresets = patch.filter_presets.filter(
            (presetKey) => !excluded.has(`preset:${presetKey}`),
        )
        if (mergeMode === 'replace') {
            nextPatch.filter_presets = keptPresets
        } else if (keptPresets.length > 0) {
            nextPatch.filter_presets = Array.from(
                new Set([...snapshot.filter_presets, ...keptPresets]),
            )
        } else if (patch.filter_presets.length === 0) {
            nextPatch.filter_presets = []
        }
    }

    if (patch.group_by !== undefined) {
        const isGroupExcluded =
            patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`)
        if (!isGroupExcluded) {
            nextPatch.group_by = patch.group_by
        } else if (mergeMode === 'replace') {
            nextPatch.group_by = snapshot.group_by
        }
    }

    if (modeApplied && patch.mode !== undefined) {
        nextPatch.mode = patch.mode
    }

    if (patch.per_page !== undefined && !modeExcluded) {
        nextPatch.per_page = patch.per_page
    }

    const shouldClearStaleDates =
        modeIsSwitching &&
        !effectiveModeIsDatePaginated &&
        (snapshot.date_start !== undefined ||
            snapshot.date_end !== undefined ||
            snapshot.date_period !== undefined ||
            isViewModeDatePaginated(schema, snapshot.mode))

    if (shouldClearStaleDates) {
        nextPatch.date_start = null
        nextPatch.date_end = null
        nextPatch.date_period = null
    } else if (!(modeExcluded && !effectiveModeIsDatePaginated)) {
        if (!excluded.has('date_window:date_window')) {
            if (patch.date_start !== undefined) {
                nextPatch.date_start = patch.date_start
            }
            if (patch.date_end !== undefined) {
                nextPatch.date_end = patch.date_end
            }
            if (patch.date_period !== undefined) {
                nextPatch.date_period = patch.date_period
            }
        } else if (mergeMode === 'replace') {
            if (snapshot.date_start !== undefined) {
                nextPatch.date_start = snapshot.date_start
            }
            if (snapshot.date_end !== undefined) {
                nextPatch.date_end = snapshot.date_end
            }
            if (snapshot.date_period !== undefined) {
                nextPatch.date_period = snapshot.date_period
            }
        }
    } else if (mergeMode === 'replace') {
        if (snapshot.date_start !== undefined) {
            nextPatch.date_start = snapshot.date_start
        }
        if (snapshot.date_end !== undefined) {
            nextPatch.date_end = snapshot.date_end
        }
        if (snapshot.date_period !== undefined) {
            nextPatch.date_period = snapshot.date_period
        }
    }

    if (!modeExcluded) {
        if (patch.view_options !== undefined) {
            const sanitizedIncoming = sanitizeViewOptions(patch.view_options)
            const keptOptions: Record<string, ViewOptionValue> = {}
            if (sanitizedIncoming) {
                for (const [optKey, optVal] of Object.entries(sanitizedIncoming)) {
                    if (!excluded.has(`view_option:${optKey}`)) {
                        keptOptions[optKey] = optVal
                    }
                }
            }

            if (Object.keys(keptOptions).length > 0) {
                if (modeIsSwitching || mergeMode === 'replace') {
                    nextPatch.view_options = keptOptions
                } else {
                    const existingOptions = sanitizeViewOptions(snapshot.view_options) ?? {}
                    nextPatch.view_options = {
                        ...existingOptions,
                        ...keptOptions,
                    }
                }
            } else if (modeIsSwitching && snapshot.view_options !== undefined) {
                nextPatch.view_options = {}
            }
        } else if (modeIsSwitching && snapshot.view_options !== undefined) {
            nextPatch.view_options = {}
        }
    }

    return nextPatch
}

function buildEffectiveAiPatch(
    patch: AiQueryPatch,
    excluded: ReadonlySet<string>,
): AiQueryPatch {
    const effective: AiQueryPatch = {}

    if (patch.search !== undefined && !excluded.has('search:search')) {
        effective.search = patch.search
    }

    if (patch.filters !== undefined) {
        const keptFilters: Record<string, FilterValue> = {}
        for (const [key, value] of Object.entries(patch.filters)) {
            if (!excluded.has(`filter:${key}`)) {
                keptFilters[key] = value
            }
        }
        if (Object.keys(keptFilters).length > 0) {
            effective.filters = keptFilters
        }
    }

    if (patch.sort !== undefined) {
        const keptSorts = patch.sort.filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0 || patch.sort.length === 0) {
            effective.sort = keptSorts.map((clause) => ({ ...clause }))
        }
    }

    if (patch.tab !== undefined) {
        const isExcluded = patch.tab !== null && excluded.has(`tab:${patch.tab}`)
        if (!isExcluded) {
            effective.tab = patch.tab
        }
    }

    if (patch.filter_presets !== undefined) {
        const keptPresets = patch.filter_presets.filter(
            (presetKey) => !excluded.has(`preset:${presetKey}`),
        )
        if (keptPresets.length > 0 || patch.filter_presets.length === 0) {
            effective.filter_presets = keptPresets
        }
    }

    if (patch.group_by !== undefined) {
        const isExcluded =
            patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`)
        if (!isExcluded) {
            effective.group_by = patch.group_by
        }
    }

    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        effective.mode = patch.mode
    }

    if (patch.per_page !== undefined) {
        effective.per_page = patch.per_page
    }

    if (!excluded.has('date_window:date_window')) {
        if (patch.date_start !== undefined) {
            effective.date_start = patch.date_start
        }
        if (patch.date_end !== undefined) {
            effective.date_end = patch.date_end
        }
        if (patch.date_period !== undefined) {
            effective.date_period = patch.date_period
        }
    }

    const modeExcluded = patch.mode !== undefined && excluded.has(`mode:${patch.mode}`)
    if (!modeExcluded && patch.view_options !== undefined) {
        const sanitized = sanitizeViewOptions(patch.view_options)
        if (sanitized) {
            const keptOptions: Record<string, string | number | boolean | null> = {}
            for (const [optKey, optVal] of Object.entries(sanitized)) {
                if (
                    !excluded.has(`view_option:${optKey}`) &&
                    (optVal === null || typeof optVal !== 'object')
                ) {
                    keptOptions[optKey] = optVal
                }
            }
            if (Object.keys(keptOptions).length > 0) {
                effective.view_options = keptOptions
            }
        }
    }

    return effective
}

const DANGEROUS_PAYLOAD_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

function hasDangerousPayloadKeys(value: unknown): boolean {
    if (value === null || typeof value !== 'object') {
        return false
    }
    if (Array.isArray(value)) {
        return value.some(hasDangerousPayloadKeys)
    }
    for (const key of Object.getOwnPropertyNames(value)) {
        if (DANGEROUS_PAYLOAD_KEYS.has(key)) {
            return true
        }
        const entry = (value as Record<string, unknown>)[key]
        if (hasDangerousPayloadKeys(entry)) {
            return true
        }
    }
    return false
}

function sanitizeTemplateParamsObject(
    params: Record<string, string | number | null>,
): Record<string, string | number | null> {
    const clean: Record<string, string | number | null> = {}
    for (const key of Object.getOwnPropertyNames(params)) {
        if (DANGEROUS_PAYLOAD_KEYS.has(key)) {
            continue
        }
        const val = params[key]
        if (val !== undefined) {
            clean[key] = val
        }
    }
    return clean
}

function promptScopeRank(tpl: AiPromptTemplateSchema): number {
    if (tpl.source === 'code' || tpl.scope === 'code') {
        return 0
    }
    if (tpl.scope === 'team') {
        return 1
    }
    return 2
}

function sortPromptTemplatesList(
    list: readonly AiPromptTemplateSchema[],
): AiPromptTemplateSchema[] {
    return [...list].sort((a, b) => {
        if (a.is_pinned !== b.is_pinned) {
            return a.is_pinned ? -1 : 1
        }
        const rankDiff = promptScopeRank(a) - promptScopeRank(b)
        if (rankDiff !== 0) {
            return rankDiff
        }
        return a.title.localeCompare(b.title, undefined, { sensitivity: 'base' })
    })
}

export function useTableAi<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseTableAiOptions<TCells>): UseTableAiReturn<TCells> {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse<TCells> | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const chosenClarificationOptionIds = shallowRef<ReadonlySet<string>>(new Set())
    const excludedPinRowKeys = shallowRef<ReadonlySet<string>>(new Set())
    const excludedCompareRowKeys = shallowRef<ReadonlySet<string>>(new Set())
    const compareDifferencesOnly = shallowRef(false)
    const lastAppliedCompare = shallowRef<LastAppliedAiCompare<TCells> | null>(null)
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const previousUiSnapshot = shallowRef<AiUiSnapshot | null>(null)
    const previousRowPinningSnapshot = shallowRef<RowPinningUndoSnapshot<TCells> | null>(null)
    const previousRowDrillDownSnapshot = shallowRef<RowDrillDownUndoSnapshot<TCells> | null>(null)
    const previousChartSnapshot = shallowRef<AiChartSnapshot | null>(null)
    const stagedChartFilters = shallowRef<Record<string, FilterValue>>({})
    const chartPreviewStatus = shallowRef<'idle' | 'loading' | 'error'>('idle')
    const chartPreviewError = shallowRef<string | null>(null)
    const chartPreviewOverride = shallowRef<AiChartResolveResponse | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const lastAppliedPinSummary = shallowRef<{
        action: 'pin' | 'unpin'
        position: 'top' | 'bottom' | null
        count: number
    } | null>(null)
    const lastAppliedDrillDownSummary = shallowRef<RowDrillDownAppliedSummary | null>(null)
    const conversationHistory = shallowRef<readonly AiConversationTurnEntry[]>([])
    const lastAppliedLocale = shallowRef<string | null>(null)
    const lastAppliedDir = shallowRef<'ltr' | 'rtl' | null>(null)
    const lastAppliedProposalId = shallowRef<string | null>(null)
    const queryError = shallowRef<string | null>(null)
    const queryErrorDetail = shallowRef<string | null>(null)
    const queryBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)
    const pendingExportPrefill = shallowRef<AiExportPrefill | null>(null)
    const pendingSchedulePrefill = shallowRef<AiSchedulePrefill | null>(null)
    const pendingAlertPrefill = shallowRef<AiAlertPrefill | null>(null)

    const summaryStatus = shallowRef<AiAsyncStatus>('idle')
    const summary = shallowRef<AiSummaryResponse | null>(null)
    const summaryQueryState = shallowRef<NonPaginatedTableQueryState | null>(null)
    const summaryError = shallowRef<string | null>(null)
    const summaryErrorDetail = shallowRef<string | null>(null)
    const summaryBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)

    const briefSnapshot = shallowRef<AiBriefSnapshot | null>(null)
    const briefSnapshotStatus = shallowRef<'idle' | 'creating' | 'ready' | 'error'>('idle')
    const briefSnapshotError = shallowRef<string | null>(null)

    const importAssistStatus = shallowRef<AiAsyncStatus>('idle')
    const importAssist = shallowRef<AiImportAssistResponse | null>(null)
    const importAssistError = shallowRef<string | null>(null)
    const importAssistErrorDetail = shallowRef<string | null>(null)
    const importAssistBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)

    const promptLibraryStatus = shallowRef<AiAsyncStatus>('idle')
    const promptTemplates = shallowRef<readonly AiPromptTemplateSchema[]>([])
    const promptLibraryError = shallowRef<string | null>(null)
    const promptOwnedCount = shallowRef(0)
    const activePromptTemplateId = shallowRef<string | null>(null)

    const triageStatus = shallowRef<AiAsyncStatus>('idle')
    const triage = shallowRef<AiApprovalTriageResponse | null>(null)
    const triageError = shallowRef<string | null>(null)
    const triageErrorDetail = shallowRef<string | null>(null)
    const lastAppliedTriageChipId = shallowRef<string | null>(null)
    const triageHandoffNotice = shallowRef<string | null>(null)

    const diagnosticStatus = shallowRef<AiAsyncStatus>('idle')
    const diagnosticResult = shallowRef<AiDiagnosticResponse | null>(null)
    const diagnosticError = shallowRef<string | null>(null)
    const diagnosticErrorDetail = shallowRef<string | null>(null)

    const actionProposalStatus = shallowRef<AiActionProposalStatus>('idle')
    const actionProposal = shallowRef<AiActionProposalResponse | null>(null)
    const actionProposalError = shallowRef<string | null>(null)
    const actionInputValues = ref<Record<string, unknown>>({})
    const actionCheckedFields = ref<Record<string, boolean>>({})
    const actionInputErrors = shallowRef<Record<string, string[]>>({})
    const actionDeselectedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const actionSelectedRowKey = ref<string | null>(null)
    const actionItemsSearch = shallowRef('')
    const actionItemsPerPage = shallowRef(25)
    const actionDrift = shallowRef<AiActionDriftState | null>(null)
    const actionDangerAcknowledged = ref(false)
    const actionDangerPhraseInput = ref('')

    const batchEditStatus = shallowRef<AiBatchEditStatus>('idle')
    const batchEditPrompt = shallowRef('')
    const batchEditResult = shallowRef<AiBatchEditStagingResponse | null>(null)
    const batchEditError = shallowRef<string | null>(null)
    const batchEditErrorDetail = shallowRef<string | null>(null)
    const batchEditPreservedManualCount = shallowRef(0)

    const formattingStatus = shallowRef<AiFormattingStatus>('idle')
    const formattingPrompt = shallowRef('')
    const formattingProposal = shallowRef<AiFormattingProposalResponse | null>(null)
    const excludedFormattingRuleIds = shallowRef<ReadonlySet<string>>(new Set())
    const previousFormattingRulesSnapshot = shallowRef<readonly ConditionalFormattingRule[] | null>(
        null,
    )
    const lastSavedFormattingProposalId = shallowRef<string | null>(null)
    const lastFormattingExplanation = shallowRef<string | null>(null)
    const formattingError = shallowRef<string | null>(null)
    const formattingErrorDetail = shallowRef<string | null>(null)
    const formattingImpactRecount = shallowRef<AiProposalImpactPreview | null>(null)
    const impactPreviewStatus = shallowRef<'idle' | 'loading' | 'ready' | 'error'>('idle')

    const formulaStatus = shallowRef<AiAsyncStatus>('idle')
    const formulaProposal = shallowRef<AiFormulaProposalResponse | null>(null)
    const formulaError = shallowRef<string | null>(null)
    const formulaErrorDetail = shallowRef<string | null>(null)

    const savedViewStatus = shallowRef<AiSavedViewStatus>('idle')
    const savedViewPrompt = shallowRef('')
    const savedViewProposal = shallowRef<AiSavedViewProposalResponse | null>(null)
    const savedViewDraft = shallowRef<AiSavedViewDraft | null>(null)
    const excludedSavedViewChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const savedViewError = shallowRef<string | null>(null)
    const savedViewErrorDetail = shallowRef<string | null>(null)
    const lastSavedView = shallowRef<SavedViewSchema | null>(null)

    const quickCreateStatus = shallowRef<AiAsyncStatus>('idle')
    const quickCreateSnippet = shallowRef('')
    const quickCreateProposal = shallowRef<AiQuickCreateProposalResponse | null>(null)
    const quickCreateFilledFields = shallowRef<Readonly<Record<string, AiQuickCreateFieldMeta>>>({})
    const quickCreateError = shallowRef<string | null>(null)
    const quickCreateErrorDetail = shallowRef<string | null>(null)
    const quickCreatePreviousSnapshot = shallowRef<{
        values: Record<string, unknown>
        errors: Record<string, string[]>
    } | null>(null)

    const outlierStatus = shallowRef<AiAsyncStatus>('idle')
    const outlierInvestigation = shallowRef<AiOutlierInvestigationResponse | null>(null)
    const outlierError = shallowRef<string | null>(null)
    const outlierErrorDetail = shallowRef<string | null>(null)
    const activeOutlierCardId = shallowRef<string | null>(null)

    const whatIfStatus = shallowRef<AiAsyncStatus>('idle')
    const whatIfPrompt = shallowRef('')
    const whatIfResult = shallowRef<AiWhatIfSimulationResponse | null>(null)
    const whatIfError = shallowRef<string | null>(null)
    const whatIfErrorDetail = shallowRef<string | null>(null)

    const intentRoute = shallowRef<AiIntentRouteWire | null>(null)
    const intentRouteStatus = shallowRef<AiAsyncStatus>('idle')
    const intentRouteError = shallowRef<string | null>(null)
    const intentRoutePartialFailures = shallowRef<readonly AiRoutedPartialFailure[]>([])

    const compoundProposal = shallowRef<AiCompoundProposalResponse<TCells> | null>(null)
    const compoundStatus = ref<AiCompoundStatus>('idle')
    const compoundError = shallowRef<string | null>(null)
    const compoundSectionIncluded = shallowRef<Record<AiCompoundSectionKey, boolean>>({
        query: true,
        formatting: true,
        saved_view: true,
    })
    const lastAppliedCompound = shallowRef<LastAppliedAiCompound | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let lastFormattingMergeMode: 'merge' | 'replace' | null = null
    let lastSubmittedPrompt = ''
    let turnSeq = 0
    let hasNonTurnAppliedSnapshot = false
    let queryController: AbortController | null = null
    let compoundController: AbortController | null = null
    let previewController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let actionProposeController: AbortController | null = null
    let actionItemsController: AbortController | null = null
    let batchEditController: AbortController | null = null
    let formattingController: AbortController | null = null
    let impactPreviewController: AbortController | null = null
    let formulaController: AbortController | null = null
    let savedViewController: AbortController | null = null
    let quickCreateController: AbortController | null = null
    let outlierController: AbortController | null = null
    let whatIfController: AbortController | null = null
    let triageController: AbortController | null = null
    let handoffController: AbortController | null = null
    let diagnosticController: AbortController | null = null
    let intentRouteController: AbortController | null = null
    const resolveControllers = new Map<string, { controller: AbortController; seq: number }>()
    let promptLibraryController: AbortController | null = null
    let promptMutationController: AbortController | null = null
    let savedViewBaseStateSnapshot: SavedViewStateSchema | null = null
    let querySeq = 0
    let compoundSeq = 0
    let previewSeq = 0
    let summarySeq = 0
    let importSeq = 0
    let actionProposeSeq = 0
    let actionItemsSeq = 0
    let batchEditSeq = 0
    let formattingSeq = 0
    let formattingEpoch = 0
    let impactPreviewSeq = 0
    let formulaSeq = 0
    let savedViewSeq = 0
    let quickCreateSeq = 0
    let outlierSeq = 0
    let whatIfSeq = 0
    let applySeq = 0
    let triageSeq = 0
    let handoffSeq = 0
    let diagnosticSeq = 0
    let intentRouteSeq = 0
    let briefSnapshotSeq = 0
    let inflightSnapshotStateKey: string | null = null
    let inflightSnapshotPromise: Promise<AiBriefSnapshot | null> | null = null
    let isDisposed = false
    let promptLibrarySeq = 0
    let promptMutationSeq = 0
    let loadedPromptSchemaKey: string | null = null
    let inFlightPromptLibraryPromise: Promise<readonly AiPromptTemplateSchema[]> | null = null
    let inFlightPromptLibrarySchemaKey: string | null = null
    let lastProposedQueryState: NonPaginatedTableQueryState | null = null
    let lastProposedSelection: {
        keys: readonly string[]
        excluded_keys: readonly string[]
        select_all_matching: boolean
        cohort?: Record<string, unknown> | null | undefined
    } | null = null
    let prevInputValuesSnapshot: Record<string, unknown> = {}
    let isSyncingActionInputs = false

    const linkedTargetTables = computed<readonly string[]>(
        () => options.getLinkedTargetTables?.() ?? [],
    )

    const canQuery = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.query &&
                s.capabilities.ai_query &&
                options.endpoints.value.ai_query,
        )
    })

    const canColumnVisibility = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.column_visibility &&
                s.capabilities.ai_column_visibility &&
                s.capabilities.column_visibility,
        )
    })

    const canColumnLayout = computed<boolean>(() => {
        const s = options.schema.value
        const caps = s.capabilities
        const hasAnyLayoutCap =
            caps.column_ordering ||
            caps.column_pinning ||
            caps.density_toggle ||
            caps.wrap_toggle !== false ||
            Boolean(caps.ai_column_resize && caps.column_resizing)
        return Boolean(
            canQuery.value &&
                s.ai?.column_layout &&
                caps.ai_column_layout &&
                hasAnyLayoutCap,
        )
    })

    const canPinRows = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.pin_rows &&
                s.capabilities.ai_pin_rows &&
                s.capabilities.row_pinning &&
                options.endpoints.value.ai_query,
        )
    })

    const canCompareRows = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.compare_rows &&
                s.capabilities.ai_compare_rows &&
                options.endpoints.value.ai_query,
        )
    })

    const canRowDrillDown = computed<boolean>(() => {
        const s = options.schema.value
        const cfg = s.ai?.row_drill_down
        if (!cfg?.enabled || !options.endpoints.value.ai_query) {
            return false
        }
        const canDetail = cfg.can_open_detail && s.capabilities.row_expanding
        const canLink =
            cfg.link_bus_mode === 'enabled' ||
            (cfg.link_bus_mode === 'auto' && linkedTargetTables.value.length > 0)
        return canDetail || canLink
    })

    const canChartComposer = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.chart_composer &&
                s.capabilities.ai_chart_composer &&
                options.endpoints.value.ai_chart_resolve,
        )
    })
    const canSummarize = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.summarize &&
                s.capabilities.ai_summarize &&
                options.endpoints.value.ai_summarize,
        )
    })

    const canImportAssist = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.import_assist &&
                s.capabilities.ai_import_assist &&
                options.endpoints.value.ai_import_assist,
        )
    })

    const canProposeAction = computed<boolean>(() => {
        const s = options.schema.value
        const e = options.endpoints.value
        const hasRowCap = Boolean(s.capabilities.ai_actions && s.ai?.actions)
        const hasBulkCap = Boolean(s.capabilities.ai_bulk_actions && s.ai?.bulk_actions)
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                (hasRowCap || hasBulkCap) &&
                e.ai_action_propose &&
                e.ai_action_items &&
                e.action,
        )
    })

    const canProposeBulkAction = computed<boolean>(() => {
        const s = options.schema.value
        const e = options.endpoints.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.bulk_actions &&
                s.capabilities.ai_bulk_actions &&
                e.ai_action_propose &&
                e.ai_action_items &&
                e.action,
        )
    })

    const canTriageApprovals = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.approval_triage &&
                s.capabilities.ai_approval_triage &&
                options.endpoints.value.ai_approval_triage,
        )
    })

    const canBatchEdit = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.batch_edits === true &&
                s.capabilities.ai_batch_edits === true &&
                s.capabilities.batch_cell_editing === true &&
                options.endpoints.value.ai_batch_edits,
        )
    })

    const canFormatRules = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.capabilities.conditional_formatting &&
                s.capabilities.ai_conditional_formatting &&
                s.ai?.conditional_formatting &&
                options.endpoints.value.ai_conditional_formatting &&
                (options.canEditFormattingRules?.value ?? false),
        )
    })

    const formattingPreviewRules = computed<readonly ConditionalFormattingRule[]>(() => {
        const currentProposal = formattingProposal.value
        if (!currentProposal) {
            return []
        }
        const excluded = excludedFormattingRuleIds.value
        const included = currentProposal.proposed_rules.filter((rule) => !excluded.has(rule.id))
        const mergeMode =
            currentProposal.merge_mode ??
            lastFormattingMergeMode ??
            options.schema.value.ai?.formatting_merge_mode ??
            'merge'
        const base =
            mergeMode === 'merge'
                ? cloneFormattingRules(options.getFormattingRules?.() ?? [])
                : []
        const combined = [...base, ...cloneFormattingRules(included)]
        return combined.map((rule, index) => ({
            ...rule,
            priority: index,
        }))
    })

    const canImpactPreview = computed<boolean>(
        () =>
            options.schema.value.capabilities.ai_dry_run_preview === true &&
            options.schema.value.ai?.dry_run_preview !== false,
    )

    const canRecountFormattingImpact = computed<boolean>(() =>
        Boolean(
            canImpactPreview.value &&
                canFormatRules.value &&
                options.endpoints.value.ai_impact_preview,
        ),
    )

    const queryImpactPreview = computed<AiProposalImpactPreview | null>(() => {
        if (!canImpactPreview.value) {
            return null
        }
        return proposal.value?.impact_preview ?? null
    })

    const batchEditImpactPreview = computed<AiProposalImpactPreview | null>(() => {
        const result = batchEditResult.value
        if (!canImpactPreview.value || result === null) {
            return null
        }
        return buildBatchEditImpactPreview(result)
    })

    const actionImpactPreview = computed<AiProposalImpactPreview | null>(() => {
        const current = actionProposal.value
        if (!canImpactPreview.value || current === null) {
            return null
        }
        return buildActionImpactPreview(current)
    })

    const formattingImpactPreview = computed<AiProposalImpactPreview | null>(() => {
        if (!canImpactPreview.value || formattingStatus.value !== 'preview') {
            return null
        }
        const current = formattingProposal.value
        if (current === null) {
            return null
        }

        const count = options.countFormattingRuleMatches
        const unionCount = options.getFormattingMatchedRowCount
        const rowCount = options.getFormattingRowCount
        if (!count || !unionCount || !rowCount) {
            return null
        }

        const rules = current.proposed_rules.filter(
            (rule) => !excludedFormattingRuleIds.value.has(rule.id),
        )
        if (rules.length === 0) {
            return null
        }

        const total = rowCount()
        const perRule: AiImpactPreviewPerRuleCount[] = []

        for (const rule of rules) {
            const matched = count(rule)
            if (matched === null) {
                return null
            }
            perRule.push({ key: rule.id, label: rule.name, matched, total })
        }

        const union = unionCount()
        if (union === null) {
            return null
        }

        return {
            kind: 'conditional_formatting',
            status: 'ready',
            matched_count: union,
            total_count: total,
            delta_vs_current: null,
            per_rule_counts: perRule,
            affected_column_summary: [],
            truncated: false,
            unavailable_reason: null,
            computed_at: new Date().toISOString(),
            cached: false,
        }
    })

    const canAuthorFormula = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.formula_columns !== false &&
                s.capabilities.ai_formula_columns &&
                options.endpoints.value.ai_formula,
        )
    })

    const canSavedViews = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.saved_views &&
                s.capabilities.ai_saved_views &&
                options.endpoints.value.ai_saved_views,
        )
    })

    const canQuickCreatePrefill = computed<boolean>(() => {
        const s = options.schema.value
        if (
            !s.capabilities.ai_quick_create ||
            s.quick_create === null ||
            s.quick_create === undefined ||
            s.quick_create.fields.length === 0 ||
            !options.endpoints.value.ai_quick_create
        ) {
            return false
        }
        return s.ai === null || s.ai === undefined || s.ai.quick_create !== false
    })

    const quickCreateMissingFields = computed<readonly AiQuickCreateMissingField[]>(() => {
        const currentProposal = quickCreateProposal.value
        if (!currentProposal) {
            return []
        }
        const activeHighlights = quickCreateFilledFields.value
        return currentProposal.missing_required_fields.filter(
            (missing) => activeHighlights[missing.field]?.status === 'missing_required',
        )
    })

    const canUndoQuickCreatePrefill = computed<boolean>(
        () => quickCreatePreviousSnapshot.value !== null,
    )

    const canExportPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.export_prefill &&
                s.capabilities.ai_export_prefill &&
                s.capabilities.exports &&
                options.endpoints.value.ai_query,
        )
    })

    const canSchedulePrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.schedule_prefill &&
                s.capabilities.ai_schedule_prefill &&
                s.capabilities.scheduled_reports &&
                options.endpoints.value.ai_query,
        )
    })

    const canAlertPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.alert_prefill &&
                s.capabilities.ai_alert_prefill &&
                s.capabilities.table_alerts &&
                options.endpoints.value.ai_query,
        )
    })

    const canViewNavigation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.view_navigation === true &&
                s.capabilities.ai_view_navigation === true,
        )
    })

    const canMultiTurn = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.multi_turn === true &&
                s.capabilities.ai_multi_turn === true &&
                (s.ai.max_turns ?? 0) > 0,
        )
    })

    const maxTurns = computed<number>(() => {
        if (!canMultiTurn.value) {
            return 0
        }
        const rawConfigured = options.schema.value.ai?.max_turns
        const configured =
            typeof rawConfigured === 'number' && Number.isFinite(rawConfigured)
                ? rawConfigured
                : 5
        return Math.max(1, Math.min(10, Math.floor(configured)))
    })

    const turnCount = computed<number>(() => conversationHistory.value.length)

    function restoreSnapshot(snapshot: TableQueryState): void {
        const currentState = options.queryState.value
        const restored = cloneQueryState(snapshot)
        if (currentState.date_start !== undefined && snapshot.date_start === undefined) {
            restored.date_start = undefined
        }
        if (currentState.date_end !== undefined && snapshot.date_end === undefined) {
            restored.date_end = undefined
        }
        if (currentState.date_period !== undefined && snapshot.date_period === undefined) {
            restored.date_period = undefined
        }
        if (currentState.view_options !== undefined && snapshot.view_options === undefined) {
            restored.view_options = undefined
        } else if (snapshot.view_options !== undefined) {
            restored.view_options = { ...snapshot.view_options }
        }
        options.applyQueryState(restored)
    }

    const canMultiLanguage = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(s.ai?.multi_language && s.capabilities.ai_multi_language)
    })

    const canDiagnose = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.diagnostics &&
                s.capabilities.ai_diagnostics &&
                options.endpoints.value.ai_diagnose,
        )
    })

    const canCopyBrief = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canSummarize.value &&
                s.ai?.copyable_brief &&
                s.capabilities.ai_copyable_brief,
        )
    })

    const canAttachBriefSnapshot = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canCopyBrief.value &&
                s.capabilities.shareable_snapshots &&
                options.endpoints.value.set &&
                options.createBriefSnapshot,
        )
    })

    const canVoiceInput = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.voice_input === true &&
                s.capabilities.ai_voice_input === true,
        )
    })

    const canInvestigateOutliers = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.outlier_investigation &&
                s.capabilities.ai_outlier_investigation &&
                options.endpoints.value.ai_investigate,
        )
    })

    const canRouteIntents = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai?.intent_routing === true &&
                s.capabilities.ai_intent_routing === true &&
                options.endpoints.value.ai_route,
        )
    })

    const canOpenAssistant = computed<boolean>(
        () =>
            canQuery.value ||
            canRowDrillDown.value ||
            canPinRows.value ||
            canCompareRows.value ||
            canExportPrefill.value ||
            canSchedulePrefill.value ||
            canAlertPrefill.value ||
            canInvestigateOutliers.value ||
            canRouteIntents.value,
    )

    const canWhatIfSimulation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.what_if_simulation &&
                s.capabilities.ai_what_if_simulation &&
                options.endpoints.value.ai_what_if,
        )
    })

    function isModeEnabled(mode: AiAssistantMode): boolean {
        if (mode === 'query') return canOpenAssistant.value
        if (mode === 'formatting') return canFormatRules.value
        if (mode === 'action') return canProposeAction.value
        if (mode === 'batch_edits') return canBatchEdit.value
        if (mode === 'formula') return canAuthorFormula.value
        if (mode === 'quick-create') return canQuickCreatePrefill.value
        return canDiagnose.value
    }

    function resolveFallbackMode(): AiAssistantMode {
        if (canOpenAssistant.value) return 'query'
        if (canFormatRules.value) return 'formatting'
        if (canProposeAction.value) return 'action'
        if (canBatchEdit.value) return 'batch_edits'
        if (canAuthorFormula.value) return 'formula'
        if (canQuickCreatePrefill.value) return 'quick-create'
        if (canDiagnose.value) return 'diagnose'
        return 'query'
    }

    const assistantMode = shallowRef<AiAssistantMode>(resolveFallbackMode())

    function setAssistantMode(mode: AiAssistantMode): void {
        if (!isModeEnabled(mode)) {
            return
        }
        assistantMode.value = mode
    }

    watch(
        [
            canOpenAssistant,
            canFormatRules,
            canProposeAction,
            canBatchEdit,
            canAuthorFormula,
            canQuickCreatePrefill,
            canDiagnose,
        ],
        () => {
            if (!isModeEnabled(assistantMode.value)) {
                assistantMode.value = resolveFallbackMode()
            }
        },
        { flush: 'sync' },
    )

    watch(
        actionInputValues,
        (nextValues) => {
            if (isSyncingActionInputs) {
                prevInputValuesSnapshot = { ...nextValues }
                return
            }
            const currentErrors = actionInputErrors.value
            let updatedErrors: Record<string, string[]> | null = null
            for (const key of Object.keys(currentErrors)) {
                if (key === '_form') {
                    continue
                }
                if (nextValues[key] !== prevInputValuesSnapshot[key]) {
                    updatedErrors ??= { ...currentErrors }
                    delete updatedErrors[key]
                }
            }
            prevInputValuesSnapshot = { ...nextValues }
            if (updatedErrors !== null) {
                actionInputErrors.value = updatedErrors
            }
        },
        { deep: true, flush: 'sync' },
    )

    watch(
        actionCheckedFields,
        (nextChecked) => {
            if (isSyncingActionInputs) {
                return
            }
            const currentErrors = actionInputErrors.value
            let updatedErrors: Record<string, string[]> | null = null
            for (const [key, checked] of Object.entries(nextChecked)) {
                if (!checked && key in currentErrors) {
                    updatedErrors ??= { ...currentErrors }
                    delete updatedErrors[key]
                }
            }
            if (updatedErrors !== null) {
                actionInputErrors.value = updatedErrors
            }
        },
        { deep: true, flush: 'sync' },
    )

    const actionSelectedCount = computed<number>(() => {
        const current = actionProposal.value
        if (!current) {
            return 0
        }
        if (current.scope === 'row') {
            return actionSelectedRowKey.value !== null && actionSelectedRowKey.value !== '' ? 1 : 0
        }
        return Math.max(0, current.eligible_count - actionDeselectedKeys.value.size)
    })

    const dangerAckSatisfied = computed<boolean>(() => {
        const current = actionProposal.value
        if (!current || !current.requires_danger_ack) {
            return true
        }
        if (!actionDangerAcknowledged.value) {
            return false
        }
        if (current.danger_confirm_phrase !== null && current.danger_confirm_phrase !== '') {
            return actionDangerPhraseInput.value.trim() === current.danger_confirm_phrase
        }
        return true
    })

    const canConfirmAiAction = computed<boolean>(() => {
        const current = actionProposal.value
        if (!current || actionProposalStatus.value !== 'ready') {
            return false
        }
        if (!current.can_execute || current.blockers.length > 0) {
            return false
        }
        if (actionSelectedCount.value <= 0 || actionDrift.value !== null) {
            return false
        }
        if (!dangerAckSatisfied.value) {
            return false
        }

        const values = actionInputValues.value
        const checked = actionCheckedFields.value
        const fieldByName = new Map<string, ActionFieldSchema>()
        for (const field of current.fields) {
            fieldByName.set(field.name, field)
            if (!isActionFieldVisible(field, values)) {
                continue
            }
            if (current.is_bulk_edit && checked[field.name] !== true) {
                continue
            }
            if (
                isActionFieldRequired(field, values) &&
                isActionFieldValueMissing(field, values[field.name])
            ) {
                return false
            }
        }

        for (const [errorKey, messages] of Object.entries(actionInputErrors.value)) {
            if (errorKey === '_form' || messages.length === 0) {
                continue
            }
            const field = fieldByName.get(errorKey)
            if (field !== undefined) {
                if (!isActionFieldVisible(field, values)) {
                    continue
                }
                if (current.is_bulk_edit && checked[field.name] !== true) {
                    continue
                }
            }
            return false
        }

        return true
    })

    const canPromptLibrary = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.prompt_library?.enabled &&
                s.capabilities.ai_prompt_library &&
                options.endpoints.value.ai_prompts &&
                (canQuery.value || canSummarize.value),
        )
    })

    const canSavePrompts = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canPromptLibrary.value && s.ai?.prompt_library?.can_save)
    })

    const canSharePrompts = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canSavePrompts.value && s.ai?.prompt_library?.can_share)
    })

    const canUnitGrounding = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canQuery.value && s.ai?.unit_grounding && s.capabilities.ai_unit_grounding)
    })

    const canValueHints = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canQuery.value && s.ai?.value_hints && s.capabilities.ai_value_hints)
    })

    const canClarificationChips = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value && s.ai?.clarification_chips && s.capabilities.ai_clarification_chips,
        )
    })

    const pendingClarifications = computed<readonly AiClarificationPrompt[]>(() => {
        const current = proposal.value
        if (!current || !canClarificationChips.value) {
            return []
        }
        const threshold = options.schema.value.ai?.clarification_confidence_threshold ?? 0.6
        const gated = current.ambiguities.length > 0 || current.confidence < threshold
        if (!gated) {
            return []
        }
        return (current.clarifications ?? []).filter((clarPrompt) =>
            clarPrompt.options.some(
                (opt) =>
                    !chosenClarificationOptionIds.value.has(
                        buildClarificationChoiceKey(clarPrompt.question, opt.id),
                    ),
            ),
        )
    })

    const canCompoundProposals = computed<boolean>(() =>
        Boolean(
            options.schema.value.capabilities.ai_compound_proposals &&
                options.endpoints.value.ai_compound &&
                ((canQuery.value && canSubmitWithIntent('auto')) ||
                    canFormatRules.value ||
                    canSavedViews.value),
        ),
    )

    const currentSchemaSignature = computed<string>(() => {
        if (options.schemaHash) {
            return options.schemaHash.value
        }
        const s = options.schema.value
        const ep = options.endpoints.value
        return JSON.stringify({
            name: s.name,
            version: s.schema_version,
            ai_prompts: ep.ai_prompts ?? null,
            cap: Boolean(s.capabilities.ai_prompt_library),
            pl: s.ai?.prompt_library ?? null,
        })
    })

    function formatAiError(
        err: unknown,
        contextOrEmptyKey: AiAssistantMode | string = 'query',
        budgetInfo?: AiBudgetExceededInfo | null,
    ): string {
        const s = options.schema.value
        const t = options.pluginTranslator

        if (err instanceof TableHttpError) {
            if (err.status === 422) {
                const firstErrors = Object.values(err.errors)[0]
                if (typeof firstErrors?.[0] === 'string' && firstErrors[0].trim() !== '') {
                    return firstErrors[0]
                }
            }

            if (err.isTokenBudgetExceeded) {
                const info =
                    budgetInfo !== undefined
                        ? budgetInfo
                        : extractBudgetExceededInfo(err, s)
                const key = info?.scope
                    ? `ai.token_budget_exceeded_${info.scope}`
                    : 'ai.token_budget_exceeded'
                if (info?.formattedResetAt) {
                    return translate(s, t, key, { reset_at: info.formattedResetAt })
                }
                return translate(s, t, `${key}_no_reset`)
            }

            const serverMessage = extractServerErrorMessage(err)
            if (serverMessage !== null) {
                return serverMessage
            }

            if (err.code === 'ai_compare_insufficient_rows') {
                const matchedCount = err.payload?.matched_count
                const minRows = err.payload?.min_rows ?? 2
                if (typeof matchedCount === 'number' && Number.isFinite(matchedCount)) {
                    if (matchedCount === 0) {
                        return translate(s, t, 'ai.compare_rows_insufficient_zero', {
                            min: minRows,
                        })
                    }
                    if (matchedCount === 1) {
                        return translate(s, t, 'ai.compare_rows_insufficient', {
                            found: matchedCount,
                            min: minRows,
                        })
                    }
                    return translate(s, t, 'ai.compare_rows_insufficient_plural', {
                        found: matchedCount,
                        min: minRows,
                    })
                }
                return translate(s, t, 'ai.compare_rows_insufficient_generic')
            }

            if (err.code && err.code in AI_ACTION_ERROR_TRANSLATIONS) {
                const translationKey = AI_ACTION_ERROR_TRANSLATIONS[err.code]
                if (translationKey) {
                    return translate(s, t, translationKey)
                }
            }

            if (err.code === 'ai_view_quota_exceeded') {
                const quota = err.payload?.quota
                const used = quota && typeof quota.used === 'number' ? quota.used : 0
                const max =
                    quota && 'max' in quota && typeof quota.max === 'number'
                        ? quota.max
                        : quota && 'limit' in quota && typeof quota.limit === 'number'
                          ? quota.limit
                          : 0
                return translate(s, t, 'ai.saved_view_quota_exceeded', {
                    used,
                    max,
                })
            }
            if (err.code === 'ai_proposal_empty') {
                if (contextOrEmptyKey === 'action') {
                    return translate(s, t, 'ai.actions.errors.ai_proposal_empty')
                }
                if (contextOrEmptyKey === 'ai.formatting.proposal_empty') {
                    const translated = translate(s, t, 'ai.formatting.proposal_empty')
                    if (translated === 'ai.formatting.proposal_empty') {
                        return 'Could not translate your prompt into valid conditional formatting rules.'
                    }
                    return translated
                }
                if (contextOrEmptyKey.includes('.')) {
                    return translate(s, t, contextOrEmptyKey)
                }
                return translate(s, t, 'ai.proposal_empty')
            }
            if (err.code === 'ai_no_editable_columns') {
                return translate(s, t, 'ai.no_editable_columns')
            }
            if (err.code === 'ai_batch_edit_target_required') {
                return translate(s, t, 'ai.batch_edit_target_required')
            }
            if (err.code === 'no_referenceable_columns') {
                return translate(s, t, 'ai.no_referenceable_columns')
            }
            if (err.code === 'ai_formula_invalid') {
                return translate(s, t, 'ai.formula_invalid')
            }
            if (err.status === 429 || err.code === 'ai_rate_limited') {
                return translate(s, t, 'ai.rate_limited')
            }
            if (err.status === 502 || err.code === 'ai_driver_error') {
                return translate(s, t, 'ai.driver_error')
            }
            if (err.status === 503 || err.code === 'ai_driver_unavailable') {
                return translate(s, t, 'ai.unavailable')
            }
            if (err.status === 403) {
                return translate(s, t, 'errors.unauthorized')
            }
            if (err.status === 504 || err.code === 'query_timeout') {
                return translate(
                    s,
                    t,
                    contextOrEmptyKey === 'diagnose'
                        ? 'ai.diagnostics_timeout'
                        : 'errors.query_timeout',
                )
            }
            return translate(s, t, 'errors.generic')
        }

        return resolveHttpErrorMessage(err, s, t, 'errors.generic')
    }

    function resolveAiFailure(
        err: unknown,
        contextOrEmptyKey: AiAssistantMode | string = 'query',
    ): {
        budgetInfo: AiBudgetExceededInfo | null
        primaryMessage: string
        detail: string | null
    } {
        const budgetInfo = extractBudgetExceededInfo(err, options.schema.value)
        const primaryMessage = formatAiError(err, contextOrEmptyKey, budgetInfo)
        return {
            budgetInfo,
            primaryMessage,
            detail: formatAiErrorDetail(err, primaryMessage),
        }
    }

    function setPrompt(value: string): void {
        prompt.value = value
    }

    function abortQueryRequest(): void {
        querySeq++
        if (queryController !== null) {
            queryController.abort()
            queryController = null
        }
    }

    function abortCompoundRequest(): void {
        compoundSeq++
        if (compoundController !== null) {
            compoundController.abort()
            compoundController = null
        }
    }

    function abortPreviewRequest(): void {
        previewSeq++
        if (previewController !== null) {
            previewController.abort()
            previewController = null
        }
    }

    function abortAllChartResolves(): void {
        for (const entry of resolveControllers.values()) {
            entry.seq++
            entry.controller.abort()
        }
        resolveControllers.clear()
    }

    function abortSummaryRequest(): void {
        summarySeq++
        if (summaryController !== null) {
            summaryController.abort()
            summaryController = null
        }
    }

    function abortImportRequest(): void {
        importSeq++
        if (importController !== null) {
            importController.abort()
            importController = null
        }
    }

    function hasAppliedUndoSnapshot(): boolean {
        return (
            previousStateSnapshot.value !== null ||
            previousUiSnapshot.value !== null ||
            previousRowPinningSnapshot.value !== null ||
            previousRowDrillDownSnapshot.value !== null ||
            previousChartSnapshot.value !== null ||
            lastAppliedCompare.value !== null ||
            lastAppliedCompound.value !== null ||
            (canMultiTurn.value && conversationHistory.value.length > 0)
        )
    }

    const canUndoLastAiQuery = computed<boolean>(() =>
        Boolean(
            lastAppliedCompound.value !== null ||
                previousStateSnapshot.value !== null ||
                previousUiSnapshot.value !== null ||
                previousRowPinningSnapshot.value !== null ||
                previousRowDrillDownSnapshot.value !== null ||
                previousChartSnapshot.value !== null ||
                (canMultiTurn.value && conversationHistory.value.length > 0),
        ),
    )

    function abortActionProposeRequest(): void {
        actionProposeSeq++
        if (actionProposeController !== null) {
            actionProposeController.abort()
            actionProposeController = null
        }
    }

    function abortActionItemsRequest(): void {
        actionItemsSeq++
        if (actionItemsController !== null) {
            actionItemsController.abort()
            actionItemsController = null
        }
    }

    function abortBatchEditRequest(): void {
        batchEditSeq++
        if (batchEditController !== null) {
            batchEditController.abort()
            batchEditController = null
        }
    }

    function abortFormattingRequest(): void {
        formattingSeq++
        if (formattingController !== null) {
            formattingController.abort()
            formattingController = null
        }
    }

    function abortImpactPreviewRequest(): void {
        impactPreviewSeq++
        if (impactPreviewController !== null) {
            impactPreviewController.abort()
            impactPreviewController = null
        }
    }

    function abortFormulaRequest(): void {
        formulaSeq++
        if (formulaController !== null) {
            formulaController.abort()
            formulaController = null
        }
    }

    function abortSavedViewRequest(): void {
        savedViewSeq++
        if (savedViewController !== null) {
            savedViewController.abort()
            savedViewController = null
        }
    }

    function abortQuickCreateRequest(): void {
        quickCreateSeq++
        if (quickCreateController !== null) {
            quickCreateController.abort()
            quickCreateController = null
        }
    }

    function abortOutlierRequest(): void {
        outlierSeq++
        if (outlierController !== null) {
            outlierController.abort()
            outlierController = null
        }
    }

    function abortWhatIfRequest(): void {
        whatIfSeq++
        if (whatIfController !== null) {
            whatIfController.abort()
            whatIfController = null
        }
    }

    function abortTriageRequest(): void {
        triageSeq++
        if (triageController !== null) {
            triageController.abort()
            triageController = null
        }
    }

    function abortHandoffRequest(): void {
        handoffSeq++
        if (handoffController !== null) {
            handoffController.abort()
            handoffController = null
        }
    }

    function abortDiagnosticRequest(): void {
        diagnosticSeq++
        if (diagnosticController !== null) {
            diagnosticController.abort()
            diagnosticController = null
        }
    }

    function abortIntentRouteRequest(): void {
        intentRouteSeq++
        if (intentRouteController !== null) {
            intentRouteController.abort()
            intentRouteController = null
        }
    }

    function abortPromptLibraryRequest(): void {
        promptLibrarySeq++
        inFlightPromptLibraryPromise = null
        inFlightPromptLibrarySchemaKey = null
        if (promptLibraryController !== null) {
            promptLibraryController.abort()
            promptLibraryController = null
        }
    }

    function abortPromptMutationRequest(): void {
        promptMutationSeq++
        if (promptMutationController !== null) {
            promptMutationController.abort()
            promptMutationController = null
        }
    }

    watch(
        [canPromptLibrary, currentSchemaSignature],
        ([enabled, nextSig]) => {
            if (!enabled) {
                abortPromptLibraryRequest()
                abortPromptMutationRequest()
                loadedPromptSchemaKey = null
                promptTemplates.value = []
                promptOwnedCount.value = 0
                activePromptTemplateId.value = null
                promptLibraryError.value = null
                promptLibraryStatus.value = 'idle'
                return
            }
            if (loadedPromptSchemaKey !== null && loadedPromptSchemaKey !== nextSig) {
                abortPromptLibraryRequest()
                loadedPromptSchemaKey = null
                promptLibraryStatus.value = 'idle'
            }
        },
        { flush: 'sync' },
    )

    function extractActionDriftState(err: TableHttpError): AiActionDriftState {
        const code: AiActionDriftState['code'] =
            err.isAiActionExpired
                ? 'ai_action_expired'
                : err.isPreviewStale
                  ? 'preview_stale'
                  : err.isRowLocked
                    ? 'row_locked'
                    : 'selection_drift'
        const fallbackKey =
            code === 'selection_drift'
                ? 'errors.selection_drift'
                : AI_ACTION_ERROR_TRANSLATIONS[code] ?? 'errors.selection_drift'
        return {
            code,
            message: extractServerErrorMessage(err) ?? translate(options.schema.value, options.pluginTranslator, fallbackKey),
            ...(err.payload?.expected_count !== undefined
                ? { expected_count: err.payload.expected_count }
                : {}),
            ...(err.payload?.actual_count !== undefined
                ? { actual_count: err.payload.actual_count }
                : {}),
            ...(err.payload?.drift_reason !== undefined
                ? { drift_reason: err.payload.drift_reason }
                : {}),
        }
    }

    function buildAiActionExecutionPayload(current: AiActionProposalResponse): ActionExecutionPayload {
        const input = buildActionFieldInput(
            current.fields,
            current.is_bulk_edit,
            actionInputValues.value,
            actionCheckedFields.value,
        )
        const dangerFields = current.requires_danger_ack
            ? {
                  danger_confirmed: actionDangerAcknowledged.value,
                  ...(current.danger_confirm_phrase !== null && current.danger_confirm_phrase !== ''
                      ? { danger_confirm_phrase: actionDangerPhraseInput.value }
                      : {}),
              }
            : {}

        if (current.scope === 'row') {
            return {
                scope: 'row',
                action: current.action_key,
                row_key: actionSelectedRowKey.value ?? '',
                input,
                ai_action_token: current.ai_action_token,
                ...dangerFields,
            }
        }

        const isMatching = current.selection_mode === 'matching'
        const baseExcluded =
            current.target_mode === 'current_selection'
                ? (lastProposedSelection?.excluded_keys ?? [])
                : []
        const mergedExcluded = Array.from(
            new Set([...baseExcluded, ...actionDeselectedKeys.value]),
        )

        return {
            scope: 'bulk',
            action: current.action_key,
            select_all_matching: isMatching,
            keys: isMatching ? [] : [...(lastProposedSelection?.keys ?? [])],
            excluded_keys: mergedExcluded,
            expected_count: actionSelectedCount.value,
            ...(current.target_mode === 'current_selection' &&
            lastProposedSelection?.cohort !== null &&
            lastProposedSelection?.cohort !== undefined
                ? { cohort: lastProposedSelection.cohort }
                : {}),
            ...(isMatching
                ? { query: lastProposedQueryState ?? toNonPaginatedQueryState(options.queryState.value) }
                : {}),
            input,
            ai_action_token: current.ai_action_token,
            ...dangerFields,
        }
    }

    async function callAiProposeEndpoint(
        endpoint: string,
        body: AiActionProposeRequestPayload,
        signal: AbortSignal,
    ): Promise<AiActionProposalResponse> {
        if (options.transport?.aiProposeAction) {
            return await options.transport.aiProposeAction(endpoint, body, { signal })
        }
        const response = await options.httpClient.request<AiActionProposalResponse>({
            url: endpoint,
            method: 'POST',
            body,
            signal,
        })
        return response.data
    }

    async function callAiItemsEndpoint(
        endpoint: string,
        body: AiActionItemsRequestPayload,
        signal: AbortSignal,
    ): Promise<AiActionItemsResponse> {
        if (options.transport?.aiActionItems) {
            return await options.transport.aiActionItems(endpoint, body, { signal })
        }
        const response = await options.httpClient.request<AiActionItemsResponse>({
            url: endpoint,
            method: 'POST',
            body,
            signal,
        })
        return response.data
    }

    function canSubmitWithIntent(intent?: AiQueryIntent): boolean {
        if (intent === undefined || intent === 'auto') {
            return (
                canQuery.value ||
                canRowDrillDown.value ||
                canPinRows.value ||
                canCompareRows.value ||
                canExportPrefill.value ||
                canSchedulePrefill.value ||
                canAlertPrefill.value
            )
        }
        if (intent === 'query') {
            return (
                canQuery.value ||
                canRowDrillDown.value ||
                canPinRows.value ||
                canCompareRows.value
            )
        }
        if (intent === 'export') {
            return canExportPrefill.value
        }
        if (intent === 'schedule') {
            return canSchedulePrefill.value
        }
        return canAlertPrefill.value
    }

    function commitAppliedAiPatch(
        patch: AiQueryPatch,
        applyOptions: {
            excluded: ReadonlySet<string>
            mergeMode: 'merge' | 'replace'
            explanation: string | null
            triageChipId: string | null
        },
    ): void {
        applySeq++
        abortPreviewRequest()
        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)

        const appliedPatch = buildAppliedPatch(
            patch,
            snapshot,
            applyOptions.excluded,
            applyOptions.mergeMode,
            options.schema.value,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedPinSummary.value = null
        lastAppliedCompare.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = applyOptions.explanation
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = applyOptions.triageChipId
        triageHandoffNotice.value = null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        lastAppliedProposalId.value = null
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        chosenClarificationOptionIds.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
    }

    function hydrateQueryProposal(data: AiQueryProposalResponse<TCells>): void {
        proposal.value = data
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = Boolean(
            data.compare_rows?.rule.highlight_differences_only ?? false,
        )
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = 'proposal'
    }

    async function executeAiQueryRequest(
        endpoint: string,
        body: AiQueryRequestPayload,
        mergeMode: 'merge' | 'replace',
        seq: number,
        controller: AbortController,
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        lastProposalMergeMode = mergeMode
        try {
            const response = await options.httpClient.request<AiQueryProposalResponse<TCells>>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            hydrateQueryProposal(response.data)
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            proposal.value = null
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            chartPreviewError.value = null
            stagedChartFilters.value = {}
            excludedPinRowKeys.value = new Set()
            excludedCompareRowKeys.value = new Set()
            compareDifferencesOnly.value = false
            queryBudgetExceeded.value = failure.budgetInfo
            queryError.value = failure.primaryMessage
            queryErrorDetail.value = failure.detail
            queryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function buildUiStateFromSnapshot(
        currentUi: AiUiSnapshot,
        includeVisibility: boolean,
        includeLayout: boolean,
    ): AiQueryUiStatePayload {
        const s = options.schema.value
        const caps = s.capabilities
        const safeColumns = s.columns.filter((c) => isSafePreferenceKey(c.key))
        const colByKey = new Map(safeColumns.map((c) => [c.key, c]))
        const allowedKeys = new Set(colByKey.keys())
        const uiState: AiQueryUiStatePayload = {}

        if (includeVisibility) {
            const visibility: Record<string, boolean> = {}
            for (const col of safeColumns) {
                const val = currentUi.columnVisibility?.[col.key]
                visibility[col.key] = val !== undefined ? Boolean(val) : !col.hidden_by_default
            }
            uiState.column_visibility = visibility
        }

        if (includeLayout) {
            if (caps.column_ordering && currentUi.columnOrder !== undefined) {
                uiState.column_order = dedupeValidKeys(currentUi.columnOrder, colByKey)
            }
            if (caps.column_pinning && currentUi.columnPinning !== undefined) {
                const left = dedupeValidKeys(
                    currentUi.columnPinning.start,
                    colByKey,
                    (col) => col.pinnable === true,
                )
                const leftSet = new Set(left)
                const right = dedupeValidKeys(
                    currentUi.columnPinning.end,
                    colByKey,
                    (col) => col.pinnable === true && !leftSet.has(col.key),
                )
                uiState.column_pinning = { left, right }
            }
            if (
                caps.density_toggle &&
                currentUi.density !== undefined &&
                VALID_DENSITIES.has(currentUi.density)
            ) {
                uiState.density = currentUi.density
            }
            if (caps.wrap_toggle !== false) {
                if (
                    currentUi.wrapMode !== undefined &&
                    VALID_WRAP_MODES.has(currentUi.wrapMode)
                ) {
                    uiState.wrap = currentUi.wrapMode
                }
                if (currentUi.columnWrapModes !== undefined) {
                    uiState.column_wrap = sanitizeWrapModes(
                        currentUi.columnWrapModes,
                        allowedKeys,
                    )
                }
            }
            if (caps.ai_column_resize && caps.column_resizing && currentUi.columnWidths) {
                const widths: Record<string, number> = {}
                for (const [key, width] of Object.entries(currentUi.columnWidths)) {
                    const col = colByKey.get(key)
                    if (
                        isSafePreferenceKey(key) &&
                        col !== undefined &&
                        col.resizable !== false &&
                        typeof width === 'number' &&
                        Number.isFinite(width) &&
                        width > 0
                    ) {
                        widths[key] = width
                    }
                }
                if (Object.keys(widths).length > 0) {
                    uiState.column_widths = widths
                }
            }
        }

        return uiState
    }

    function buildQueryUiState(): AiQueryUiStatePayload | undefined {
        if (!(canColumnVisibility.value || canColumnLayout.value) || !options.getUiSnapshot) {
            return undefined
        }
        const uiState = buildUiStateFromSnapshot(
            options.getUiSnapshot(),
            canColumnVisibility.value,
            canColumnLayout.value,
        )
        return Object.keys(uiState).length > 0 ? uiState : undefined
    }

    function buildAiQueryRequestBody(
        trimmed: string,
        mergeMode: 'merge' | 'replace',
        requestOptions?: {
            intent?: AiQueryIntent | undefined
            responseLocale?: string | null | undefined
            stateOverride?: AiClarificationStateOverride | undefined
        },
    ): AiQueryRequestPayload {
        let pinnedRowsPayload: AiPinnedRowsInput | undefined
        if (canPinRows.value && options.getRowPinning) {
            const currentPins = options.getRowPinning()
            const top = currentPins.top.slice(0, MAX_CLIENT_PINNED_ROWS_PER_BAND)
            const bottom = currentPins.bottom.slice(0, MAX_CLIENT_PINNED_ROWS_PER_BAND)
            if (top.length > 0 || bottom.length > 0) {
                pinnedRowsPayload = { top, bottom }
            }
        }

        const stateOverride = requestOptions?.stateOverride
        let requestState: Partial<TableQueryState>
        if (stateOverride) {
            const merged = mergeClarificationState(options.queryState.value, stateOverride)
            requestState = {
                ...toNonPaginatedQueryState(merged),
                ...(stateOverride.per_page !== undefined ? { per_page: merged.per_page } : {}),
                ...(stateOverride.date_start === null ? { date_start: null } : {}),
                ...(stateOverride.date_end === null ? { date_end: null } : {}),
                ...(stateOverride.date_period === null ? { date_period: null } : {}),
            }
        } else {
            requestState = toNonPaginatedQueryState(options.queryState.value)
        }
        if (canViewNavigation.value) {
            // Omit stale SSR/page-load timestamp so PHP resolves relative dates in live timezone.
            const { now: _omittedNow, ...rest } = requestState
            requestState = rest
        }

        const wireHistory: AiConversationTurnWire[] | undefined =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? conversationHistory.value.slice(-maxTurns.value).map((turn) => ({
                      prompt: turn.prompt,
                      applied_explanation: turn.applied_explanation,
                      applied_patch: turn.applied_patch,
                  }))
                : undefined

        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const linkedTables = linkedTargetTables.value.slice(0, 10)
        const uiState = buildQueryUiState()
        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: requestState,
            merge_mode: mergeMode,
            ...(pinnedRowsPayload !== undefined ? { pinned_rows: pinnedRowsPayload } : {}),
            ...(requestOptions?.intent !== undefined ? { intent: requestOptions.intent } : {}),
            ...(wireHistory ? { history: wireHistory } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
            ...(canRowDrillDown.value && linkedTables.length > 0
                ? { linked_tables: linkedTables }
                : {}),
            ...(uiState !== undefined ? { ui_state: uiState } : {}),
        }

        return body
    }

    async function submitAiQueryInternal(
        rawPrompt: string,
        requestOptions:
            | {
                  mergeMode?: 'merge' | 'replace' | undefined
                  intent?: AiQueryIntent | undefined
                  responseLocale?: string | null | undefined
                  stateOverride?: AiClarificationStateOverride | undefined
              }
            | undefined,
        preserveChosenClarifications: boolean,
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canSubmitWithIntent(requestOptions?.intent) || !endpoint) {
            return null
        }

        abortQueryRequest()
        abortPreviewRequest()
        options.setEphemeralFormattingRules?.([])
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode
        lastSubmittedPrompt = trimmed

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        excludedChipKeys.value = new Set()
        if (!preserveChosenClarifications) {
            chosenClarificationOptionIds.value = new Set()
        }
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}

        const body = buildAiQueryRequestBody(trimmed, mergeMode, requestOptions)

        return executeAiQueryRequest(endpoint, body, mergeMode, seq, controller)
    }

    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            intent?: AiQueryIntent | undefined
            responseLocale?: string | null | undefined
            stateOverride?: AiClarificationStateOverride | undefined
        },
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        return submitAiQueryInternal(rawPrompt, requestOptions, false)
    }

    async function resolveClarification(
        option: AiClarificationOption,
        promptQuestion?: string,
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        if (queryStatus.value === 'loading') {
            return null
        }

        const resolvedQuestion =
            promptQuestion ??
            proposal.value?.clarifications?.find((clarPrompt) =>
                clarPrompt.options.some((opt) => opt === option || opt.id === option.id),
            )?.question ??
            ''
        const choiceKey = buildClarificationChoiceKey(resolvedQuestion, option.id)

        if (chosenClarificationOptionIds.value.has(choiceKey)) {
            return null
        }
        chosenClarificationOptionIds.value = new Set([
            ...chosenClarificationOptionIds.value,
            choiceKey,
        ])

        const base = lastSubmittedPrompt || prompt.value.trim()
        const patch = option.prompt_patch?.trim() ?? ''
        const maxLen = Math.max(20, options.schema.value.ai?.max_prompt_length ?? 500)
        const nextPrompt = (
            patch === '' ? base : base === '' ? patch : `${base} ${patch}`
        ).slice(0, maxLen)

        const result = await submitAiQueryInternal(
            nextPrompt,
            {
                stateOverride: option.state_override ?? undefined,
            },
            true,
        )
        if (result === null) {
            const rolledBack = new Set(chosenClarificationOptionIds.value)
            rolledBack.delete(choiceKey)
            chosenClarificationOptionIds.value = rolledBack
        }
        return result
    }

    async function submitAiCompound(
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            formattingMergeMode?: 'merge' | 'replace' | undefined
            sections?: AiCompoundSectionKey[] | undefined
            responseLocale?: string | null | undefined
        },
    ): Promise<AiCompoundProposalResponse<TCells> | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_compound
        if (trimmed === '' || !canCompoundProposals.value || !endpoint) {
            return null
        }

        abortCompoundRequest()
        abortQueryRequest()
        abortPreviewRequest()
        options.setEphemeralFormattingRules?.([])

        const seq = compoundSeq
        const controller = new AbortController()
        compoundController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode
        lastSubmittedPrompt = trimmed

        compoundStatus.value = 'loading'
        compoundError.value = null
        compoundProposal.value = null
        compoundSectionIncluded.value = { query: true, formatting: true, saved_view: true }
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}

        const baseBody = buildAiQueryRequestBody(trimmed, mergeMode, {
            responseLocale: requestOptions?.responseLocale,
        })

        const includesSavedView = Boolean(
            requestOptions?.sections?.includes('saved_view') && canSavedViews.value,
        )
        let savedViewUiState: AiCompoundRequestPayload['ui_state'] | undefined
        if (includesSavedView) {
            const currentViewColumns = options.getCurrentViewState?.().columns
            if (currentViewColumns !== undefined) {
                savedViewUiState = {
                    ...(baseBody.ui_state ?? {}),
                    columns: cloneSavedViewColumns(currentViewColumns),
                }
            } else if (options.getUiSnapshot) {
                const fallbackUiState = buildUiStateFromSnapshot(
                    options.getUiSnapshot(),
                    Boolean(options.schema.value.capabilities.column_visibility),
                    true,
                )
                const mergedUiState: AiCompoundRequestPayload['ui_state'] = {
                    ...fallbackUiState,
                    ...(baseBody.ui_state ?? {}),
                }
                if (Object.keys(mergedUiState).length > 0) {
                    savedViewUiState = mergedUiState
                }
            }
        }
        const activeViewId = includesSavedView
            ? options.getActiveViewId
                ? options.getActiveViewId()
                : (options.queryState.value.view ?? null)
            : undefined
        const allViews = includesSavedView ? (options.getViews?.() ?? []) : []
        const clientViews: AiSavedViewClientViewSummary[] | undefined =
            includesSavedView && options.schema.value.preference_driver === 'client'
                ? allViews
                      .filter((view) => !view.is_preset)
                      .slice(0, 50)
                      .map((view) => ({
                          id: view.id,
                          name: view.name,
                          group: view.group,
                      }))
                : undefined

        const body: AiCompoundRequestPayload = {
            ...baseBody,
            ...(savedViewUiState !== undefined ? { ui_state: savedViewUiState } : {}),
            ...(requestOptions?.sections !== undefined
                ? { sections: requestOptions.sections }
                : {}),
            ...(requestOptions?.formattingMergeMode !== undefined
                ? { formatting_merge_mode: requestOptions.formattingMergeMode }
                : {}),
            ...(includesSavedView ? { active_view_id: activeViewId } : {}),
            ...(clientViews !== undefined ? { client_views: clientViews } : {}),
        }

        try {
            const response = await options.httpClient.request<
                | { compound_proposal: AiCompoundProposalResponse<TCells> }
                | AiCompoundProposalResponse<TCells>
            >({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== compoundSeq || controller.signal.aborted) {
                return null
            }

            compoundController = null
            const rawData = response.data
            const data =
                rawData !== null &&
                typeof rawData === 'object' &&
                'compound_proposal' in rawData &&
                rawData.compound_proposal !== undefined
                    ? rawData.compound_proposal
                    : (rawData as AiCompoundProposalResponse<TCells>)

            compoundProposal.value = data
            compoundError.value = null
            compoundSectionIncluded.value = { query: true, formatting: true, saved_view: true }
            compoundStatus.value = 'proposal'
            return data
        } catch (err) {
            if (isAbortError(err) || seq !== compoundSeq || controller.signal.aborted) {
                return null
            }

            compoundController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err, 'ai.compound.proposal_empty')
            compoundProposal.value = null
            compoundError.value = failure.primaryMessage
            compoundStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function toggleCompoundSection(section: AiCompoundSectionKey): void {
        compoundSectionIncluded.value = {
            ...compoundSectionIncluded.value,
            [section]: !compoundSectionIncluded.value[section],
        }
    }

    function stageCompoundSavedViewSection(section: AiSavedViewProposalResponse): boolean {
        const sourceViewId = section.target_view_id ?? section.duplicate_source_view_id
        const matchedView = sourceViewId
            ? (options.getViews?.() ?? []).find((view) => view.id === sourceViewId)
            : undefined
        savedViewBaseStateSnapshot = matchedView
            ? cloneSavedViewState(matchedView.state)
            : (options.getCurrentViewState?.() ?? null)
        savedViewProposal.value = section
        savedViewDraft.value = {
            name: section.name,
            group: section.group ?? '',
            is_default: section.is_default,
            is_pinned: section.is_pinned,
            is_shared: section.permissions.can_share ? section.is_shared : false,
            is_locked:
                section.permissions.can_share &&
                section.permissions.can_lock &&
                section.is_shared
                    ? section.is_locked
                    : false,
            apply_after_save: true,
        }
        excludedSavedViewChipKeys.value = new Set()
        savedViewError.value = null
        savedViewErrorDetail.value = null
        savedViewStatus.value = 'proposal'
        return true
    }

    async function applyAiCompoundProposal(): Promise<void> {
        const compound = compoundProposal.value
        if (!compound) {
            return
        }

        const included = { ...compoundSectionIncluded.value }
        const querySection = included.query ? compound.sections.query : null
        const formattingSection = included.formatting ? compound.sections.formatting : null
        const savedViewSection = included.saved_view ? compound.sections.saved_view : null

        if (querySection === null && formattingSection === null && savedViewSection === null) {
            return
        }

        // 1. query (reuses FEAT-09/25/32 apply path, including ui_patch + chart + snapshots)
        if (querySection !== null) {
            proposal.value = querySection
            await applyAiProposal()
        }

        // 2. formatting: ephemeral bucket when transient, otherwise FEAT-16 draft preview
        let transientApplied = false
        if (formattingSection !== null) {
            if (formattingSection.transient === true && options.setEphemeralFormattingRules) {
                options.setEphemeralFormattingRules(
                    formattingSection.proposed_rules.map((rule) => ({
                        ...rule,
                        transient: true as const,
                    })),
                )
                transientApplied = true
            } else {
                formattingProposal.value = formattingSection
                excludedFormattingRuleIds.value = new Set()
                lastFormattingMergeMode = formattingSection.merge_mode ?? 'merge'
                formattingStatus.value = 'preview'
                options.setDraftFormattingRules?.(formattingPreviewRules.value)
            }
        }

        // 3. saved view is staged only; confirm persists through the existing modal
        let stagedSavedView = false
        if (savedViewSection !== null) {
            stagedSavedView = stageCompoundSavedViewSection(savedViewSection)
        }

        lastAppliedCompound.value = {
            proposalId: compound.proposal_id,
            included,
            transientApplied,
            stagedSavedView,
        }
        if (compound.explanation) {
            lastAppliedExplanation.value = compound.explanation
        } else if (querySection === null) {
            lastAppliedExplanation.value =
                formattingSection?.explanation ?? savedViewSection?.explanation ?? null
        }
        queryStatus.value = 'applied'
        compoundStatus.value = 'applied'
        compoundProposal.value = null
        compoundSectionIncluded.value = { query: true, formatting: true, saved_view: true }
    }

    function discardAiCompoundProposal(): void {
        abortCompoundRequest()
        compoundProposal.value = null
        compoundError.value = null
        compoundSectionIncluded.value = { query: true, formatting: true, saved_view: true }
        if (lastAppliedCompound.value?.transientApplied) {
            options.setEphemeralFormattingRules?.([])
        }
        compoundStatus.value = lastAppliedCompound.value !== null ? 'applied' : 'idle'
    }

    async function saveCompoundFormattingSection(): Promise<boolean> {
        const section = compoundProposal.value?.sections.formatting ?? null
        if (!section) {
            return false
        }
        formattingProposal.value = section
        excludedFormattingRuleIds.value = new Set()
        lastFormattingMergeMode = section.merge_mode ?? 'merge'
        formattingStatus.value = 'preview'
        const saved = await saveAiFormattingProposal()
        if (saved) {
            options.setEphemeralFormattingRules?.([])
            compoundSectionIncluded.value = {
                ...compoundSectionIncluded.value,
                formatting: false,
            }
        }
        return saved
    }

    async function resolveChartForState(
        spec: AiChartProposalSpec,
        state: Partial<TableQueryState>,
    ): Promise<AiChartResolveResponse | null> {
        const endpoint = options.endpoints.value.ai_chart_resolve
        if (!canChartComposer.value || !endpoint) {
            return null
        }

        const existing = resolveControllers.get(spec.key)
        const nextSeq = (existing?.seq ?? 0) + 1
        existing?.controller.abort()

        const controller = new AbortController()
        resolveControllers.set(spec.key, { controller, seq: nextSeq })

        const body: AiChartResolveRequestPayload = {
            spec: toWireChartSpec(spec),
            state,
        }

        try {
            const response = await options.httpClient.request<AiChartResolveResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            const latest = resolveControllers.get(spec.key)
            if (!latest || latest.seq !== nextSeq || controller.signal.aborted) {
                return null
            }

            resolveControllers.delete(spec.key)
            return response.data
        } catch (err) {
            const latest = resolveControllers.get(spec.key)
            if (isAbortError(err) || !latest || latest.seq !== nextSeq || controller.signal.aborted) {
                return null
            }

            resolveControllers.delete(spec.key)
            const errObj = err instanceof Error ? err : new Error(String(err))
            options.onError?.(errObj)
            return null
        }
    }

    async function updateProposedChartSpec(
        patch: Partial<AiChartResolveRequestPayload['spec']>,
        filterOverride?: Record<string, FilterValue>,
    ): Promise<AiChartResolveResponse | null> {
        const currentProposal = proposal.value
        const currentSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal?.chart_proposal ?? null
        const endpoint = options.endpoints.value.ai_chart_resolve
        if (!currentProposal || !currentSpec || !canChartComposer.value || !endpoint) {
            return null
        }

        if (filterOverride !== undefined) {
            const nextStaged: Record<string, FilterValue> = { ...stagedChartFilters.value }
            for (const [key, value] of Object.entries(filterOverride)) {
                if (value === null || isEmptyFilterValue(value)) {
                    delete nextStaged[key]
                } else {
                    nextStaged[key] = value
                }
            }
            stagedChartFilters.value = nextStaged
        }

        abortPreviewRequest()
        const seq = previewSeq
        const controller = new AbortController()
        previewController = controller
        chartPreviewStatus.value = 'loading'
        chartPreviewError.value = null

        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const candidateState = buildCandidateState(
            currentProposal,
            options.queryState.value,
            excludedChipKeys.value,
            mergeMode,
            options.schema.value,
            stagedChartFilters.value,
        )

        const body: AiChartResolveRequestPayload = {
            spec: toWireChartSpec(currentSpec, patch),
            state: candidateState,
        }

        try {
            const response = await options.httpClient.request<AiChartResolveResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== previewSeq || controller.signal.aborted) {
                return null
            }

            previewController = null
            chartPreviewOverride.value = response.data
            chartPreviewStatus.value = 'idle'
            chartPreviewError.value = null
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== previewSeq || controller.signal.aborted) {
                return null
            }

            previewController = null
            chartPreviewError.value = formatAiError(err)
            chartPreviewStatus.value = 'error'
            const errObj = err instanceof Error ? err : new Error(String(err))
            options.onError?.(errObj)
            return null
        }
    }

    function toggleProposalChip(chipKey: string): void {
        const next = new Set(excludedChipKeys.value)
        if (next.has(chipKey)) {
            next.delete(chipKey)
        } else {
            next.add(chipKey)
        }
        excludedChipKeys.value = next

        const currentProposal = proposal.value
        const effectiveSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal?.chart_proposal ?? null
        if (!currentProposal || !effectiveSpec || !canChartComposer.value || chipKey.startsWith('chart:')) {
            return
        }

        const chartChip = currentProposal.applied_chips.find((chip) => chip.type === 'chart')
        const chartChipKey = chartChip ? buildProposalChipKey(chartChip) : `chart:${effectiveSpec.key}`
        if (!next.has(chartChipKey)) {
            void updateProposedChartSpec({})
        }
    }

    function toggleProposalPinRow(rowKey: string): void {
        const next = new Set(excludedPinRowKeys.value)
        if (next.has(rowKey)) {
            next.delete(rowKey)
        } else {
            next.add(rowKey)
        }
        excludedPinRowKeys.value = next
    }

    function setAllProposalPinRows(included: boolean): void {
        if (included) {
            excludedPinRowKeys.value = new Set()
            return
        }
        const rows = proposal.value?.row_pinning?.rows ?? []
        excludedPinRowKeys.value = new Set(rows.map((row) => row.key))
    }

    function toggleProposalCompareRow(rowKey: string): void {
        const next = new Set(excludedCompareRowKeys.value)
        if (next.has(rowKey)) {
            next.delete(rowKey)
        } else {
            next.add(rowKey)
        }
        excludedCompareRowKeys.value = next
    }

    function setCompareDifferencesOnly(value: boolean): void {
        compareDifferencesOnly.value = Boolean(value)
    }

    function reopenLastAiComparison(): void {
        const last = lastAppliedCompare.value
        if (!last) {
            return
        }
        options.openCompareModal?.(last.rows, last.options)
    }

    function clearProposalUiState(nextStatus: AiQueryStatus): void {
        if (nextStatus === 'idle') {
            lastAppliedProposalId.value = null
        }
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        chosenClarificationOptionIds.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = nextStatus
    }

    async function applyAiProposal(): Promise<void> {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        const excluded = excludedChipKeys.value
        const stagedFilters = stagedChartFilters.value
        const hasStagedFilters = Object.keys(stagedFilters).length > 0
        const currentState = options.queryState.value
        const stateSnapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'

        const drillDownProposal = currentProposal.row_drill_down ?? null
        const drillDownTarget =
            drillDownProposal?.matched && drillDownProposal.target
                ? drillDownProposal.target
                : null

        const allowQueryPatch = canQuery.value || drillDownTarget !== null
        const hasEffectiveQueryPatch =
            allowQueryPatch &&
            (hasPatchQueryFields(
                currentProposal.patch,
                excluded,
                options.schema.value,
                currentState.mode,
            ) ||
                (canQuery.value && hasStagedFilters))

        const gatedUiPatch = filterEnabledUiPatch(
            currentProposal.ui_patch,
            canColumnVisibility.value,
            canColumnLayout.value,
        )
        const currentUiSnapshot =
            gatedUiPatch && options.getUiSnapshot ? options.getUiSnapshot() : null
        const nextUiSnapshot =
            gatedUiPatch && currentUiSnapshot && options.applyUiSnapshot
                ? buildAppliedUiSnapshot(
                      gatedUiPatch,
                      currentUiSnapshot,
                      options.schema.value,
                      excluded,
                  )
                : null

        const pinPayload = currentProposal.row_pinning ?? null
        const includedPinRows = pinPayload
            ? pinPayload.rows.filter((row) => !excludedPinRowKeys.value.has(row.key))
            : []

        const compareProposal = currentProposal.compare_rows ?? null
        const includedCompareItems = getIncludedCompareRows(
            currentProposal,
            excludedCompareRowKeys.value,
        )
        const hasReadyCompare =
            compareProposal !== null &&
            compareProposal.status === 'ready' &&
            includedCompareItems.length >= compareProposal.rule.min_rows

        const effectiveSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal.chart_proposal ?? null
        const effectivePreview =
            chartPreviewOverride.value?.chart_preview ?? currentProposal.chart_preview ?? null
        const chartChip = currentProposal.applied_chips.find((chip) => chip.type === 'chart')
        const isChartExcluded = chartChip
            ? excluded.has(buildProposalChipKey(chartChip))
            : effectiveSpec
              ? excluded.has(`chart:${effectiveSpec.key}`)
              : false
        const activeChartEntry: ComposedAiChartEntry | null =
            effectiveSpec &&
            effectivePreview &&
            !isChartExcluded &&
            effectivePreview.currency_status !== 'blocked'
                ? { spec: effectiveSpec, preview: effectivePreview }
                : null

        const hasRawPatch = Object.values(currentProposal.patch).some((v) => v !== undefined)
        const hasRawUiPatch = Boolean(
            currentProposal.ui_patch && Object.keys(currentProposal.ui_patch).length > 0,
        )
        const isPureReplaceReset =
            canQuery.value &&
            mergeMode === 'replace' &&
            !hasEffectiveQueryPatch &&
            currentProposal.applied_chips.length === 0 &&
            !hasRawPatch &&
            !hasRawUiPatch &&
            pinPayload === null &&
            compareProposal === null &&
            (currentProposal.prefill ?? null) === null &&
            (currentProposal.row_drill_down ?? null) === null &&
            (currentProposal.chart_proposal ?? null) === null

        const shouldBuildQueryPatch = hasEffectiveQueryPatch || isPureReplaceReset

        const appliedPatch = shouldBuildQueryPatch
            ? buildAppliedPatch(
                  currentProposal.patch,
                  stateSnapshot,
                  excluded,
                  mergeMode,
                  options.schema.value,
              )
            : null

        if (appliedPatch !== null && hasStagedFilters) {
            appliedPatch.filters = cleanFilterMap({
                ...(appliedPatch.filters ?? stateSnapshot.filters),
                ...stagedFilters,
            })
        }

        const hasQueryChanges =
            appliedPatch !== null &&
            (Object.keys(appliedPatch).some((k) => k !== 'page' && k !== 'cursor') ||
                isPureReplaceReset)

        if (
            !hasQueryChanges &&
            nextUiSnapshot === null &&
            includedPinRows.length === 0 &&
            !hasReadyCompare &&
            drillDownTarget === null &&
            activeChartEntry === null
        ) {
            return
        }

        const currentSeq = ++applySeq
        abortPreviewRequest()

        const pinSnapshot =
            includedPinRows.length > 0 && options.captureRowPinningSnapshot
                ? options.captureRowPinningSnapshot()
                : null

        const drillDownSnapshot =
            drillDownTarget !== null
                ? (options.captureRowDrillDownSnapshot?.() ?? null)
                : null

        const initialLinkedLabels = drillDownTarget
            ? drillDownTarget.linked_tables.map((entry) => entry.label)
            : []

        let nextChartSnapshot: AiChartSnapshot | null = null
        let capturedPrevCharts: AiChartSnapshot | null = null
        if (activeChartEntry !== null && options.getChartSnapshot && options.applyChartSnapshot) {
            const prior = options.getChartSnapshot()
            capturedPrevCharts = {
                composedCharts: [...prior.composedCharts],
                isChartsExpanded: prior.isChartsExpanded,
            }
            const withoutDup = prior.composedCharts.filter(
                (entry) => entry.spec.key !== activeChartEntry.spec.key,
            )
            const combined = [...withoutDup, activeChartEntry]
            const bounded =
                combined.length > MAX_COMPOSED_CHARTS
                    ? combined.slice(combined.length - MAX_COMPOSED_CHARTS)
                    : combined
            nextChartSnapshot = {
                composedCharts: bounded,
                isChartsExpanded: true,
            }
        }

        previousStateSnapshot.value = hasQueryChanges ? stateSnapshot : null
        previousUiSnapshot.value =
            nextUiSnapshot !== null && currentUiSnapshot !== null
                ? capturePreviousUiSnapshot(currentUiSnapshot, nextUiSnapshot)
                : null
        previousRowPinningSnapshot.value = pinSnapshot
        previousRowDrillDownSnapshot.value = drillDownSnapshot
        previousChartSnapshot.value = capturedPrevCharts

        let modalRowsToOpen: readonly TableRow<TCells>[] | null = null
        let modalOptionsToOpen: CompareModalOpenOptions | null = null
        if (hasReadyCompare && compareProposal !== null) {
            const serializedRows = includedCompareItems.map((item) => item.row)
            modalOptionsToOpen = {
                highlightDifferencesOnly: compareDifferencesOnly.value,
                focusColumns:
                    compareProposal.rule.focus_columns.length > 0
                        ? [...compareProposal.rule.focus_columns]
                        : null,
                compareColumns: compareProposal.compare_columns ?? null,
                maxRows: compareProposal.rule.max_rows,
            }
            lastAppliedCompare.value = {
                rows: serializedRows,
                options: modalOptionsToOpen,
            }
            modalRowsToOpen = serializedRows
        } else {
            lastAppliedCompare.value = null
        }

        if (canMultiTurn.value && hasQueryChanges) {
            const effectivePatch = buildEffectiveAiPatch(
                currentProposal.patch,
                excluded,
            )
            const entry: AiConversationTurnEntry = {
                id: `turn-${++turnSeq}`,
                prompt: lastSubmittedPrompt || prompt.value.trim(),
                applied_explanation: currentProposal.explanation,
                applied_patch: effectivePatch,
                previous_state: stateSnapshot,
                applied_at: Date.now(),
                ...(currentProposal.response_locale !== undefined
                    ? { response_locale: currentProposal.response_locale }
                    : {}),
                ...(currentProposal.response_dir !== undefined
                    ? { response_dir: currentProposal.response_dir }
                    : {}),
            }
            conversationHistory.value = [...conversationHistory.value, entry].slice(
                -maxTurns.value,
            )
            prompt.value = ''
            lastSubmittedPrompt = ''
        }

        hasNonTurnAppliedSnapshot =
            !hasQueryChanges &&
            (nextUiSnapshot !== null ||
                pinSnapshot !== null ||
                hasReadyCompare ||
                drillDownSnapshot !== null ||
                capturedPrevCharts !== null)
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = currentProposal.explanation
        lastAppliedPinSummary.value =
            pinPayload !== null && includedPinRows.length > 0
                ? {
                      action: pinPayload.action,
                      position: pinPayload.position,
                      count: includedPinRows.length,
                  }
                : null
        lastAppliedDrillDownSummary.value =
            drillDownTarget !== null && drillDownProposal !== null
                ? {
                      action: drillDownProposal.rule.action,
                      primaryLabel: drillDownTarget.primary_label,
                      openedMode:
                          drillDownProposal.rule.action === 'focus_link_bus'
                              ? null
                              : drillDownTarget.presentation,
                      openedViaFallbackDrawer: false,
                      detailTabLabel: drillDownTarget.detail_tab_label,
                      subTableLabel: drillDownTarget.sub_table_label,
                      linkedTargets: initialLinkedLabels,
                  }
                : null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedLocale.value = currentProposal.response_locale ?? null
        lastAppliedDir.value = currentProposal.response_dir ?? null
        lastAppliedProposalId.value =
            typeof currentProposal.proposal_id === 'string' &&
            currentProposal.proposal_id.trim() !== ''
                ? currentProposal.proposal_id
                : null
        clearProposalUiState('applied')

        if (nextUiSnapshot !== null && options.applyUiSnapshot) {
            options.applyUiSnapshot(nextUiSnapshot)
        }

        if (hasQueryChanges && appliedPatch !== null) {
            options.applyQueryState(appliedPatch)
        }

        if (pinPayload !== null && includedPinRows.length > 0 && options.applyRowPinningBatch) {
            options.applyRowPinningBatch({
                action: pinPayload.action,
                ...(pinPayload.position !== null ? { position: pinPayload.position } : {}),
                rows: includedPinRows.map((item) => ({
                    key: item.key,
                    ...(item.row !== undefined ? { row: item.row } : {}),
                })),
            })
        }

        if (modalRowsToOpen !== null && modalOptionsToOpen !== null) {
            options.openCompareModal?.(modalRowsToOpen, modalOptionsToOpen)
        }

        if (nextChartSnapshot !== null && options.applyChartSnapshot) {
            options.applyChartSnapshot(nextChartSnapshot)
        }

        if (drillDownTarget !== null && drillDownProposal !== null && options.executeRowDrillDown) {
            const result = await options.executeRowDrillDown({
                action: drillDownProposal.rule.action,
                rowKey: drillDownTarget.key,
                row: drillDownTarget.row,
                presentation: drillDownTarget.presentation,
                detailTab: drillDownTarget.detail_tab,
                subTableKey: drillDownTarget.sub_table_key,
            })

            if (applySeq === currentSeq && queryStatus.value === 'applied') {
                const labelByKey = new Map(
                    drillDownTarget.linked_tables.map((entry) => [entry.key, entry.label]),
                )
                const resolvedLinkedTargets =
                    result.linkedTargets.length > 0
                        ? result.linkedTargets.map((key) => labelByKey.get(key) ?? key)
                        : initialLinkedLabels

                lastAppliedDrillDownSummary.value = {
                    action: drillDownProposal.rule.action,
                    primaryLabel: drillDownTarget.primary_label,
                    openedMode: result.openedMode,
                    openedViaFallbackDrawer: result.openedViaFallbackDrawer,
                    detailTabLabel: drillDownTarget.detail_tab_label,
                    subTableLabel: drillDownTarget.sub_table_label,
                    linkedTargets: resolvedLinkedTargets,
                }
            }
        }
    }

    function stageWorkflowPrefill(
        prefill: AiWorkflowPrefill | null | undefined,
    ): AiWorkflowPrefill | null {
        if (!prefill) {
            return null
        }
        if (prefill.kind === 'export' && prefill.export) {
            pendingExportPrefill.value = {
                ...prefill.export,
                ...(prefill.export.columns ? { columns: [...prefill.export.columns] } : {}),
            }
            return prefill
        }
        if (prefill.kind === 'schedule' && prefill.schedule) {
            pendingSchedulePrefill.value = {
                ...prefill.schedule,
                ...(prefill.schedule.columns ? { columns: [...prefill.schedule.columns] } : {}),
                cadence: { ...prefill.schedule.cadence },
                recipients: [...prefill.schedule.recipients],
            }
            return prefill
        }
        if (prefill.kind === 'alert' && prefill.alert) {
            pendingAlertPrefill.value = {
                ...prefill.alert,
                condition: { ...prefill.alert.condition },
                cadence: { ...prefill.alert.cadence },
                recipients: [...prefill.alert.recipients],
            }
            return prefill
        }
        return null
    }

    function applyAiProposalAndStagePrefill(): AiWorkflowPrefill | null {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return null
        }

        const staged = stageWorkflowPrefill(currentProposal.prefill)
        void applyAiProposal()
        if (staged !== null && proposal.value === currentProposal) {
            clearProposalUiState(hasAppliedUndoSnapshot() ? 'applied' : 'idle')
        }
        return staged
    }

    function clearPendingPrefill(kind?: 'export' | 'schedule' | 'alert'): void {
        if (kind === undefined || kind === 'export') {
            pendingExportPrefill.value = null
        }
        if (kind === undefined || kind === 'schedule') {
            pendingSchedulePrefill.value = null
        }
        if (kind === undefined || kind === 'alert') {
            pendingAlertPrefill.value = null
        }
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        abortPreviewRequest()
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        chosenClarificationOptionIds.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        const nextStatus: AiQueryStatus = hasAppliedUndoSnapshot() ? 'applied' : 'idle'
        if (nextStatus === 'idle') {
            lastAppliedProposalId.value = null
        }
        queryStatus.value = nextStatus
        if (formattingProposal.value === null) {
            intentRoute.value = null
            intentRouteError.value = null
            intentRoutePartialFailures.value = []
            intentRouteStatus.value = 'idle'
        }
    }

    function stepBackToTurn(turnIndex: number): void {
        if (
            !Number.isInteger(turnIndex) ||
            turnIndex < 0 ||
            turnIndex >= conversationHistory.value.length
        ) {
            return
        }
        const targetTurn = conversationHistory.value[turnIndex]
        if (!targetTurn) {
            return
        }

        applySeq++
        abortPreviewRequest()
        abortQueryRequest()
        const nextHistory = conversationHistory.value.slice(0, turnIndex)
        const newTail = nextHistory[nextHistory.length - 1] ?? null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = nextHistory
        previousStateSnapshot.value = newTail ? newTail.previous_state : null
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedPinSummary.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedCompare.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = newTail ? newTail.applied_explanation : null
        lastAppliedLocale.value = newTail ? (newTail.response_locale ?? null) : null
        lastAppliedDir.value = newTail ? (newTail.response_dir ?? null) : null
        lastAppliedProposalId.value = null
        compareDifferencesOnly.value = false
        lastProposalMergeMode = null
        clearProposalUiState(newTail ? 'applied' : 'idle')

        restoreSnapshot(targetTurn.previous_state)
    }

    function undoLastAiQuery(): void {
        const compound = lastAppliedCompound.value
        if (compound !== null) {
            if (compound.transientApplied) {
                options.setEphemeralFormattingRules?.([])
            }
            if (compound.stagedSavedView) {
                discardAiSavedViewProposal()
            }
            lastAppliedCompound.value = null

            // Formatting-only compound: nothing else was applied, so do not step back a
            // conversation turn or restore a query snapshot that was never taken.
            if (!compound.included.query) {
                if (options.clearEphemeralFormattingRules) {
                    options.clearEphemeralFormattingRules()
                }
                compoundStatus.value = 'idle'
                lastAppliedExplanation.value = null
                clearProposalUiState(hasAppliedUndoSnapshot() ? 'applied' : 'idle')
                return
            }
            compoundStatus.value = 'idle'
        }

        if (!hasNonTurnAppliedSnapshot && canMultiTurn.value && conversationHistory.value.length > 0) {
            const uiSnapshot = previousUiSnapshot.value
            const pinSnapshot = previousRowPinningSnapshot.value
            const drillDownSnapshot = previousRowDrillDownSnapshot.value
            const chartSnapshot = previousChartSnapshot.value
            if (uiSnapshot !== null && options.applyUiSnapshot) {
                options.applyUiSnapshot(uiSnapshot)
            }
            if (pinSnapshot !== null) {
                options.restoreRowPinningSnapshot?.(pinSnapshot)
            }
            if (drillDownSnapshot !== null) {
                options.restoreRowDrillDownSnapshot?.(drillDownSnapshot)
            }
            if (chartSnapshot !== null && options.applyChartSnapshot) {
                options.applyChartSnapshot({
                    composedCharts: [...chartSnapshot.composedCharts],
                    isChartsExpanded: chartSnapshot.isChartsExpanded,
                })
            }
            stepBackToTurn(conversationHistory.value.length - 1)
            return
        }

        const snapshot = previousStateSnapshot.value
        const uiSnapshot = previousUiSnapshot.value
        const pinSnapshot = previousRowPinningSnapshot.value
        const drillDownSnapshot = previousRowDrillDownSnapshot.value
        const chartSnapshot = previousChartSnapshot.value
        if (
            snapshot === null &&
            uiSnapshot === null &&
            pinSnapshot === null &&
            drillDownSnapshot === null &&
            chartSnapshot === null
        ) {
            lastAppliedProposalId.value = null
            return
        }

        applySeq++
        abortPreviewRequest()

        let restoredUi: AiUiSnapshot | null = null
        if (uiSnapshot !== null) {
            restoredUi = {}
            if (uiSnapshot.columnVisibility !== undefined) {
                restoredUi.columnVisibility = { ...uiSnapshot.columnVisibility }
            }
            if (uiSnapshot.columnOrder !== undefined) {
                restoredUi.columnOrder = [...uiSnapshot.columnOrder]
            }
            if (uiSnapshot.columnPinning !== undefined) {
                restoredUi.columnPinning = {
                    start: [...uiSnapshot.columnPinning.start],
                    end: [...uiSnapshot.columnPinning.end],
                }
            }
            if (uiSnapshot.density !== undefined) {
                restoredUi.density = uiSnapshot.density
            }
            if (uiSnapshot.wrapMode !== undefined) {
                restoredUi.wrapMode = uiSnapshot.wrapMode
            }
            if (uiSnapshot.columnWrapModes !== undefined) {
                restoredUi.columnWrapModes = { ...uiSnapshot.columnWrapModes }
            }
            if (uiSnapshot.columnWidths !== undefined) {
                restoredUi.columnWidths = { ...uiSnapshot.columnWidths }
            }
        }

        hasNonTurnAppliedSnapshot = false
        const priorTurn =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? (conversationHistory.value[conversationHistory.value.length - 1] ?? null)
                : null

        previousStateSnapshot.value = priorTurn ? priorTurn.previous_state : null
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = priorTurn ? priorTurn.applied_explanation : null
        lastAppliedPinSummary.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedCompare.value = null
        lastAppliedLocale.value = priorTurn ? (priorTurn.response_locale ?? null) : null
        lastAppliedDir.value = priorTurn ? (priorTurn.response_dir ?? null) : null
        lastAppliedProposalId.value = null
        compareDifferencesOnly.value = false
        clearProposalUiState(priorTurn ? 'applied' : 'idle')

        if (restoredUi !== null && options.applyUiSnapshot) {
            options.applyUiSnapshot(restoredUi)
        }
        if (pinSnapshot !== null) {
            options.restoreRowPinningSnapshot?.(pinSnapshot)
        }
        if (drillDownSnapshot !== null) {
            options.restoreRowDrillDownSnapshot?.(drillDownSnapshot)
        }
        if (snapshot !== null) {
            restoreSnapshot(snapshot)
        }
        if (chartSnapshot !== null && options.applyChartSnapshot) {
            options.applyChartSnapshot({
                composedCharts: [...chartSnapshot.composedCharts],
                isChartsExpanded: chartSnapshot.isChartsExpanded,
            })
        }
    }

    function resetConversation(resetOptions?: {
        restoreInitialState?: boolean | undefined
    }): void {
        applySeq++
        abortPreviewRequest()
        abortQueryRequest()
        abortCompoundRequest()
        options.setEphemeralFormattingRules?.([])
        const initialSnapshot =
            resetOptions?.restoreInitialState === true
                ? (conversationHistory.value[0]?.previous_state ?? previousStateSnapshot.value)
                : null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = []
        compoundProposal.value = null
        compoundStatus.value = 'idle'
        compoundError.value = null
        compoundSectionIncluded.value = { query: true, formatting: true, saved_view: true }
        lastAppliedCompound.value = null
        previousStateSnapshot.value = null
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedPinSummary.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedCompare.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        lastAppliedProposalId.value = null
        compareDifferencesOnly.value = false
        prompt.value = ''
        lastSubmittedPrompt = ''
        lastProposalMergeMode = null
        intentRoute.value = null
        intentRouteError.value = null
        intentRoutePartialFailures.value = []
        intentRouteStatus.value = 'idle'
        clearProposalUiState('idle')

        if (initialSnapshot !== null) {
            restoreSnapshot(initialSnapshot)
        }
    }

    async function executeAiSummaryRequest(
        endpoint: string,
        body: AiSummaryRequestPayload,
        seq: number,
        controller: AbortController,
    ): Promise<AiSummaryResponse | null> {
        try {
            const response = await options.httpClient.request<AiSummaryResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            const nextStateKey = serializeQueryStateKey(body.state)
            if (briefSnapshot.value?.stateKey !== nextStateKey) {
                clearBriefSnapshot()
            }
            summaryQueryState.value = body.state
            summary.value = response.data
            summaryError.value = null
            summaryErrorDetail.value = null
            summaryBudgetExceeded.value = null
            summaryStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            summaryBudgetExceeded.value = failure.budgetInfo
            summaryError.value = failure.primaryMessage
            summaryErrorDetail.value = failure.detail
            summaryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function requestAiSummary(
        focusPrompt?: string,
        requestOptions?: { responseLocale?: string | null | undefined },
    ): Promise<AiSummaryResponse | null> {
        const endpoint = options.endpoints.value.ai_summarize
        if (!canSummarize.value || !endpoint) {
            return null
        }

        abortSummaryRequest()
        const seq = summarySeq
        const controller = new AbortController()
        summaryController = controller

        summaryStatus.value = 'loading'
        summaryError.value = null
        summaryErrorDetail.value = null
        summaryBudgetExceeded.value = null

        const frozenState = toNonPaginatedQueryState(options.queryState.value)
        const trimmedFocus = focusPrompt?.trim()
        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const body: AiSummaryRequestPayload = {
            state: frozenState,
            ...(trimmedFocus ? { prompt: trimmedFocus } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
        }

        return executeAiSummaryRequest(endpoint, body, seq, controller)
    }

    function clearBriefSnapshot(): void {
        briefSnapshotSeq++
        inflightSnapshotStateKey = null
        inflightSnapshotPromise = null
        briefSnapshot.value = null
        briefSnapshotStatus.value = 'idle'
        briefSnapshotError.value = null
    }

    function clearAiSummary(): void {
        abortSummaryRequest()
        summary.value = null
        summaryQueryState.value = null
        summaryError.value = null
        summaryErrorDetail.value = null
        summaryBudgetExceeded.value = null
        summaryStatus.value = 'idle'
        clearBriefSnapshot()
    }

    async function ensureBriefSnapshot(): Promise<AiBriefSnapshot | null> {
        const frozenState = summaryQueryState.value
        if (
            isDisposed ||
            !canAttachBriefSnapshot.value ||
            !frozenState ||
            !options.createBriefSnapshot
        ) {
            return null
        }

        const stateKey = serializeQueryStateKey(frozenState)
        if (briefSnapshot.value?.stateKey === stateKey) {
            return briefSnapshot.value
        }

        if (inflightSnapshotPromise !== null && inflightSnapshotStateKey === stateKey) {
            return inflightSnapshotPromise
        }

        const seq = ++briefSnapshotSeq
        inflightSnapshotStateKey = stateKey
        briefSnapshotStatus.value = 'creating'
        briefSnapshotError.value = null

        const createPromise = (async (): Promise<AiBriefSnapshot | null> => {
            try {
                const response = await options.createBriefSnapshot!(frozenState)
                if (isDisposed || seq !== briefSnapshotSeq) {
                    return null
                }

                if (!response) {
                    briefSnapshotStatus.value = 'error'
                    briefSnapshotError.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.brief_snapshot_error',
                    )
                    return null
                }

                const validUrl = validateSnapshotResponseUrl(
                    response.url,
                    options.schema.value.url_param_prefix,
                )
                if (!validUrl || !SAFE_SNAPSHOT_ID_RE.test(response.snapshot_id)) {
                    briefSnapshotStatus.value = 'error'
                    briefSnapshotError.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.brief_snapshot_error',
                    )
                    return null
                }

                const created: AiBriefSnapshot = {
                    snapshotId: response.snapshot_id,
                    url: validUrl,
                    expiresAt: response.expires_at ?? null,
                    ttlDays:
                        response.ttl_days ??
                        options.schema.value.ai?.snapshot_ttl_days ??
                        null,
                    stateKey,
                }
                briefSnapshot.value = created
                briefSnapshotStatus.value = 'ready'
                briefSnapshotError.value = null
                return created
            } catch (err) {
                if (isDisposed || seq !== briefSnapshotSeq) {
                    return null
                }
                briefSnapshotStatus.value = 'error'
                briefSnapshotError.value = resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'ai.brief_snapshot_error',
                )
                return null
            } finally {
                if (seq === briefSnapshotSeq && inflightSnapshotStateKey === stateKey) {
                    inflightSnapshotPromise = null
                    inflightSnapshotStateKey = null
                }
            }
        })()

        inflightSnapshotPromise = createPromise
        return createPromise
    }

    function recordBriefCopy(format: AiBriefFormat, snapshot: AiBriefSnapshot | null): void {
        if (
            !canCopyBrief.value ||
            options.schema.value.ai?.copyable_brief_audit !== true ||
            !options.auditBriefCopy
        ) {
            return
        }
        options.auditBriefCopy({
            format,
            includedSnapshot: snapshot !== null,
            snapshotId: snapshot?.snapshotId ?? null,
        })
    }

    async function requestAiImportAssist(
        importToken: string,
    ): Promise<AiImportAssistResponse | null> {
        const endpoint = options.endpoints.value.ai_import_assist
        const trimmedToken = importToken.trim()
        if (!canImportAssist.value || !endpoint || trimmedToken === '') {
            return null
        }

        abortImportRequest()
        const seq = importSeq
        const controller = new AbortController()
        importController = controller

        importAssistStatus.value = 'loading'
        importAssistError.value = null
        importAssistErrorDetail.value = null
        importAssistBudgetExceeded.value = null

        const body: AiImportAssistRequestPayload = {
            import_token: trimmedToken,
        }

        try {
            const response = await options.httpClient.request<AiImportAssistResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            importAssist.value = response.data
            importAssistError.value = null
            importAssistErrorDetail.value = null
            importAssistBudgetExceeded.value = null
            importAssistStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            importAssistBudgetExceeded.value = failure.budgetInfo
            importAssistError.value = failure.primaryMessage
            importAssistErrorDetail.value = failure.detail
            importAssistStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyAiImportSuggestions(minConfidence = 0.8): Record<string, string> {
        const mergedMapping: Record<string, string> = {
            ...(options.getImportMapping?.() ?? {}),
        }
        const current = importAssist.value
        if (!current) {
            return mergedMapping
        }

        for (const suggestion of current.suggestions) {
            if (
                suggestion.suggested_header !== null &&
                suggestion.suggested_header !== '' &&
                suggestion.confidence >= minConfidence
            ) {
                mergedMapping[suggestion.column_key] = suggestion.suggested_header
            }
        }

        options.setImportMapping?.(mergedMapping)
        return mergedMapping
    }

    function setBatchEditPrompt(value: string): void {
        batchEditPrompt.value = value
    }

    function stageAiBatchEditDrafts(
        result: AiBatchEditStagingResponse,
        stageOptions?: { overwriteManual?: boolean | undefined },
    ): void {
        if (result.drafts.length > 0) {
            options.toggleBatchEditMode?.(true)
        }

        let preservedCount = 0
        for (const draft of result.drafts) {
            const cellKey = `${draft.row_key}:${draft.column}`
            const existing = options.dirtyCells?.value.get(cellKey)
            if (
                existing !== undefined &&
                existing.source !== 'ai' &&
                stageOptions?.overwriteManual !== true
            ) {
                preservedCount++
                continue
            }

            options.stageCellChange?.(draft.row_key, draft.column, draft.proposed_value, {
                interaction: draft.interaction,
                payload: { value: draft.proposed_value },
                version: draft._version,
                originalValue: draft.current_value,
                source: 'ai',
                rowLabel: draft.row_label,
                columnLabel: draft.column_label,
                currentDisplay: draft.current_display,
                proposedDisplay: draft.proposed_display,
                requiresConfirm: draft.requires_confirm,
            })
        }

        batchEditPreservedManualCount.value = preservedCount
    }

    async function requestAiBatchEdits(
        rawPrompt: string,
        requestOptions?: { useSelection?: boolean | undefined; overwriteManual?: boolean | undefined },
    ): Promise<AiBatchEditStagingResponse | null> {
        batchEditPrompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_batch_edits
        if (trimmed === '' || !canBatchEdit.value || !endpoint) {
            return null
        }

        abortBatchEditRequest()
        const seq = batchEditSeq
        const controller = new AbortController()
        batchEditController = controller

        batchEditStatus.value = 'loading'
        batchEditError.value = null
        batchEditErrorDetail.value = null
        batchEditPreservedManualCount.value = 0

        const selectedKeys =
            requestOptions?.useSelection !== false
                ? (options.selectedRowKeys?.value ?? [])
                : []
        const body: AiBatchEditRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(selectedKeys.length > 0 ? { selected_row_keys: [...selectedKeys] } : {}),
        }

        try {
            const response = await options.httpClient.request<AiBatchEditStagingResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== batchEditSeq || controller.signal.aborted) {
                return null
            }

            batchEditController = null
            batchEditResult.value = response.data
            batchEditError.value = null
            batchEditErrorDetail.value = null
            stageAiBatchEditDrafts(response.data, {
                overwriteManual: requestOptions?.overwriteManual,
            })
            batchEditStatus.value = 'staged'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== batchEditSeq || controller.signal.aborted) {
                return null
            }

            batchEditController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'batch_edits')
            batchEditResult.value = null
            batchEditError.value = primaryMessage
            batchEditErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            batchEditStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyBatchEditTargetFilter(): void {
        const patch = batchEditResult.value?.target_query_patch
        if (!patch) {
            return
        }

        const nextPatch = buildAppliedPatch(
            patch,
            cloneQueryState(options.queryState.value),
            new Set(),
            'replace',
            options.schema.value,
        )

        options.applyQueryState(nextPatch)
    }

    function setSavedViewPrompt(value: string): void {
        savedViewPrompt.value = value
    }

    function hydrateSavedViewProposal(
        data: AiSavedViewProposalResponse,
        fallbackViewState?: SavedViewStateSchema,
    ): void {
        const sourceViewId = data.target_view_id ?? data.duplicate_source_view_id
        const matchedView = sourceViewId
            ? (options.getViews?.() ?? []).find((view) => view.id === sourceViewId)
            : undefined
        const currentViewState =
            fallbackViewState ??
            cloneSavedViewState(
                options.getCurrentViewState
                    ? options.getCurrentViewState()
                    : buildFallbackViewState(options.queryState.value),
            )

        savedViewBaseStateSnapshot = matchedView
            ? cloneSavedViewState(matchedView.state)
            : currentViewState
        savedViewProposal.value = data
        savedViewDraft.value = {
            name: data.name,
            group: data.group ?? '',
            is_default: data.is_default,
            is_pinned: data.is_pinned,
            is_shared: data.permissions.can_share ? data.is_shared : false,
            is_locked:
                data.permissions.can_share && data.permissions.can_lock && data.is_shared
                    ? data.is_locked
                    : false,
            apply_after_save: true,
        }
        excludedSavedViewChipKeys.value = new Set()
        savedViewError.value = null
        savedViewErrorDetail.value = null
        savedViewStatus.value = 'proposal'
    }

    async function submitAiSavedView(
        rawPrompt: string,
    ): Promise<AiSavedViewProposalResponse | null> {
        savedViewPrompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_saved_views
        if (trimmed === '' || !canSavedViews.value || !endpoint) {
            return null
        }

        abortSavedViewRequest()
        const seq = savedViewSeq
        const controller = new AbortController()
        savedViewController = controller

        savedViewStatus.value = 'loading'
        savedViewError.value = null
        savedViewErrorDetail.value = null
        excludedSavedViewChipKeys.value = new Set()

        const currentViewState = cloneSavedViewState(
            options.getCurrentViewState
                ? options.getCurrentViewState()
                : buildFallbackViewState(options.queryState.value),
        )
        const activeViewId = options.getActiveViewId
            ? options.getActiveViewId()
            : (options.queryState.value.view ?? null)
        const allViews = options.getViews?.() ?? []
        const clientViews: AiSavedViewClientViewSummary[] | undefined =
            options.schema.value.preference_driver === 'client'
                ? allViews
                      .filter((view) => !view.is_preset)
                      .slice(0, 50)
                      .map((view) => ({
                          id: view.id,
                          name: view.name,
                          group: view.group,
                      }))
                : undefined

        const body: AiSavedViewRequestPayload = {
            prompt: trimmed,
            active_view_id: activeViewId,
            state: {
                ...toNonPaginatedQueryState(options.queryState.value),
                per_page: options.queryState.value.per_page,
            },
            ...(currentViewState.columns !== undefined
                ? { ui_state: { columns: cloneSavedViewColumns(currentViewState.columns) } }
                : {}),
            ...(clientViews !== undefined ? { client_views: clientViews } : {}),
        }

        try {
            const response = await options.httpClient.request<AiSavedViewProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== savedViewSeq || controller.signal.aborted) {
                return null
            }

            savedViewController = null
            const data = response.data
            hydrateSavedViewProposal(data, currentViewState)
            return data
        } catch (err) {
            if (isAbortError(err) || seq !== savedViewSeq || controller.signal.aborted) {
                return null
            }

            savedViewController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            savedViewProposal.value = null
            savedViewDraft.value = null
            savedViewBaseStateSnapshot = null
            savedViewError.value = primaryMessage
            savedViewErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            savedViewStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function updateSavedViewDraft(patch: Partial<AiSavedViewDraft>): void {
        const current = savedViewDraft.value
        if (!current) {
            return
        }
        const canShare = savedViewProposal.value?.permissions.can_share ?? true
        const canLock = savedViewProposal.value?.permissions.can_lock ?? true
        const nextIsShared = canShare
            ? (patch.is_shared !== undefined ? patch.is_shared : current.is_shared)
            : false
        const rawIsLocked = canLock
            ? (patch.is_locked !== undefined ? patch.is_locked : current.is_locked)
            : false

        savedViewDraft.value = {
            ...current,
            ...patch,
            is_shared: nextIsShared,
            is_locked: nextIsShared ? rawIsLocked : false,
        }
    }

    function toggleSavedViewProposalChip(chipKey: string): void {
        const next = new Set(excludedSavedViewChipKeys.value)
        if (next.has(chipKey)) {
            next.delete(chipKey)
        } else {
            next.add(chipKey)
        }
        excludedSavedViewChipKeys.value = next
    }

    async function confirmAiSavedView(): Promise<SavedViewSchema | null> {
        const currentProposal = savedViewProposal.value
        const currentDraft = savedViewDraft.value
        if (!currentProposal || !currentDraft) {
            return null
        }

        const trimmedName = currentDraft.name.trim()
        if (trimmedName === '') {
            savedViewError.value = 'Please enter a view name.'
            savedViewErrorDetail.value = null
            return null
        }

        const finalState = buildEffectiveSavedViewState(
            currentProposal,
            savedViewBaseStateSnapshot ?? currentProposal.proposed_state,
            excludedSavedViewChipKeys.value,
        )
        const trimmedGroup = currentDraft.group.trim()
        const canShare = currentProposal.permissions.can_share
        const canLock = canShare && currentProposal.permissions.can_lock
        const input: SaveViewInput | UpdateViewInput = {
            name: trimmedName,
            group: trimmedGroup !== '' ? trimmedGroup : null,
            is_default: currentDraft.is_default,
            is_pinned: currentDraft.is_pinned,
            ...(canShare
                ? {
                      is_shared: currentDraft.is_shared,
                      is_locked: canLock && currentDraft.is_shared && currentDraft.is_locked,
                  }
                : {}),
            state: finalState,
        }

        savedViewStatus.value = 'saving'
        savedViewError.value = null
        savedViewErrorDetail.value = null

        try {
            const saved =
                currentProposal.operation === 'update' && currentProposal.target_view_id !== null
                    ? await (options.updateView?.(
                          currentProposal.target_view_id,
                          input as UpdateViewInput,
                      ) ?? Promise.resolve(null))
                    : await (options.saveView?.(input as SaveViewInput) ?? Promise.resolve(null))

            if (!saved) {
                const rawViewError = options.getViewError?.()
                savedViewError.value =
                    rawViewError && rawViewError.trim() !== ''
                        ? rawViewError
                        : translate(options.schema.value, options.pluginTranslator, 'errors.generic')
                savedViewStatus.value = 'proposal'
                return null
            }

            if (currentDraft.apply_after_save) {
                options.applyView?.(saved.id)
            }

            lastSavedView.value = saved
            savedViewProposal.value = null
            savedViewDraft.value = null
            excludedSavedViewChipKeys.value = new Set()
            savedViewBaseStateSnapshot = null
            savedViewError.value = null
            savedViewErrorDetail.value = null
            savedViewStatus.value = 'saved'
            return saved
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            savedViewError.value = primaryMessage
            savedViewErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            savedViewStatus.value = 'proposal'
            options.onError?.(errObj)
            return null
        }
    }

    function discardAiSavedViewProposal(): void {
        abortSavedViewRequest()
        savedViewProposal.value = null
        savedViewDraft.value = null
        excludedSavedViewChipKeys.value = new Set()
        savedViewBaseStateSnapshot = null
        savedViewError.value = null
        savedViewErrorDetail.value = null
        savedViewStatus.value = 'idle'
    }

    function setQuickCreateSnippet(value: string): void {
        quickCreateSnippet.value = value
    }

    function buildSanitizedExistingQuickCreateValues(): Record<string, unknown> {
        const fields = options.schema.value.quick_create?.fields ?? []
        const rawExisting = options.getQuickCreateValues?.() ?? {}
        return extractNonDefaultQuickCreateValues(fields, rawExisting)
    }

    function hydrateQuickCreateProposal(data: AiQuickCreateProposalResponse): void {
        const priorValues = cloneRecordValues(options.getQuickCreateValues?.() ?? {})
        const priorErrors = cloneErrorsMap(options.getQuickCreateErrors?.() ?? {})
        quickCreatePreviousSnapshot.value = {
            values: priorValues,
            errors: priorErrors,
        }

        const sanitizedValues = cloneRecordValues(data.values ?? {})
        const mergedErrors = buildMergedQuickCreateErrors(priorErrors, data)

        quickCreateProposal.value = data
        quickCreateFilledFields.value = buildQuickCreateHighlightMap(data)
        quickCreateError.value = null
        quickCreateErrorDetail.value = null
        quickCreateStatus.value = 'ready'

        options.applyQuickCreatePrefill?.(sanitizedValues, mergedErrors)
    }

    async function submitAiQuickCreate(
        rawSnippet: string,
        requestOptions?: { mergeMode?: AiQuickCreateMergeMode | undefined },
    ): Promise<AiQuickCreateProposalResponse | null> {
        quickCreateSnippet.value = rawSnippet
        const trimmed = rawSnippet.trim()
        const endpoint = options.endpoints.value.ai_quick_create
        if (trimmed === '' || !canQuickCreatePrefill.value || !endpoint) {
            return null
        }

        abortQuickCreateRequest()
        const seq = quickCreateSeq
        const controller = new AbortController()
        quickCreateController = controller

        const mergeMode: AiQuickCreateMergeMode = requestOptions?.mergeMode ?? 'fill_empty'

        quickCreateStatus.value = 'loading'
        quickCreateError.value = null
        quickCreateErrorDetail.value = null

        const body: AiQuickCreateRequestPayload = {
            snippet: trimmed,
            existing_values: buildSanitizedExistingQuickCreateValues(),
            merge_mode: mergeMode,
        }

        try {
            const response = await options.httpClient.request<AiQuickCreateProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== quickCreateSeq || controller.signal.aborted) {
                return null
            }

            quickCreateController = null
            hydrateQuickCreateProposal(response.data)
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== quickCreateSeq || controller.signal.aborted) {
                return null
            }

            quickCreateController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            quickCreateError.value = primaryMessage
            quickCreateErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            quickCreateStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearQuickCreateFieldHighlight(fieldName: string): void {
        if (!(fieldName in quickCreateFilledFields.value)) {
            return
        }
        const next = { ...quickCreateFilledFields.value }
        delete next[fieldName]
        quickCreateFilledFields.value = next
    }

    function undoQuickCreatePrefill(): void {
        const snapshot = quickCreatePreviousSnapshot.value
        if (!snapshot) {
            return
        }

        quickCreatePreviousSnapshot.value = null
        quickCreateProposal.value = null
        quickCreateFilledFields.value = {}
        quickCreateError.value = null
        quickCreateErrorDetail.value = null
        quickCreateStatus.value = 'idle'

        options.applyQuickCreatePrefill?.(
            cloneRecordValues(snapshot.values),
            cloneErrorsMap(snapshot.errors),
        )
    }

    function dismissQuickCreatePrefill(): void {
        abortQuickCreateRequest()
        quickCreatePreviousSnapshot.value = null
        quickCreateProposal.value = null
        quickCreateFilledFields.value = {}
        quickCreateError.value = null
        quickCreateErrorDetail.value = null
        quickCreateStatus.value = 'idle'
    }

    async function requestOutlierInvestigation(
        rawPrompt?: string | null,
    ): Promise<AiOutlierInvestigationResponse | null> {
        const endpoint = options.endpoints.value.ai_investigate
        if (!canInvestigateOutliers.value || !endpoint) {
            return null
        }

        abortOutlierRequest()
        const seq = outlierSeq
        const controller = new AbortController()
        outlierController = controller

        outlierStatus.value = 'loading'
        outlierError.value = null
        outlierErrorDetail.value = null

        const trimmed = typeof rawPrompt === 'string' ? rawPrompt.trim() : ''
        const body: AiOutlierInvestigationRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            prompt: trimmed === '' ? null : trimmed,
        }

        try {
            const response = await options.httpClient.request<AiOutlierInvestigationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            outlierInvestigation.value = response.data
            outlierError.value = null
            outlierErrorDetail.value = null
            activeOutlierCardId.value = null
            outlierStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            outlierError.value = primaryMessage
            outlierErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            outlierStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function requestApprovalTriage(
        rawPrompt?: string | null,
        requestOptions?: { forceRefresh?: boolean | undefined },
    ): Promise<AiApprovalTriageResponse | null> {
        const endpoint = options.endpoints.value.ai_approval_triage
        if (!canTriageApprovals.value || !endpoint) {
            return null
        }

        abortTriageRequest()
        const seq = triageSeq
        const controller = new AbortController()
        triageController = controller

        triageStatus.value = 'loading'
        triageError.value = null
        triageErrorDetail.value = null
        triageHandoffNotice.value = null

        const trimmed = typeof rawPrompt === 'string' ? rawPrompt.trim() : ''
        const body: AiApprovalTriageRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmed !== '' ? { prompt: trimmed } : {}),
            ...(requestOptions?.forceRefresh ? { force_refresh: true } : {}),
        }

        try {
            const response = await options.httpClient.request<AiApprovalTriageResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== triageSeq || controller.signal.aborted) {
                return null
            }

            triageController = null
            triage.value = response.data
            triageError.value = null
            triageErrorDetail.value = null
            triageStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== triageSeq || controller.signal.aborted) {
                return null
            }

            triageController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            triageError.value = primaryMessage
            triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            triageStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyOutlierCard(card: AiOutlierInvestigationCard): void {
        applySeq++
        abortPreviewRequest()
        const snapshot = cloneQueryState(options.queryState.value)
        const nextPatch = buildAppliedPatch(
            card.patch,
            snapshot,
            new Set(),
            'merge',
            options.schema.value,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedPinSummary.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedCompare.value = null
        activeOutlierCardId.value = card.id
        lastAppliedExplanation.value = card.title
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        lastAppliedProposalId.value = null
        compareDifferencesOnly.value = false
        clearProposalUiState('applied')

        options.applyQueryState(nextPatch)
    }

    function clearAiBatchEdit(): void {
        abortBatchEditRequest()
        batchEditResult.value = null
        batchEditError.value = null
        batchEditErrorDetail.value = null
        batchEditPreservedManualCount.value = 0
        batchEditStatus.value = 'idle'
    }

    function setFormattingPrompt(value: string): void {
        formattingPrompt.value = value
    }

    function resetFormattingImpactRecount(): void {
        abortImpactPreviewRequest()
        formattingImpactRecount.value = null
        impactPreviewStatus.value = 'idle'
    }

    function clearFormattingDraftState(keepUndoSnapshot = false): void {
        resetFormattingImpactRecount()
        formattingProposal.value = null
        excludedFormattingRuleIds.value = new Set()
        formattingError.value = null
        formattingErrorDetail.value = null
        if (!keepUndoSnapshot) {
            previousFormattingRulesSnapshot.value = null
            lastSavedFormattingProposalId.value = null
            lastFormattingExplanation.value = null
        }
        options.setDraftFormattingRules?.(null)
        options.setEphemeralFormattingRules?.([])
    }

    function resetFormattingState(): void {
        formattingEpoch++
        abortFormattingRequest()
        lastFormattingMergeMode = null
        lastSavedFormattingProposalId.value = null
        clearFormattingDraftState(false)
        formattingStatus.value = 'idle'
    }

    function hydrateFormattingProposal(data: AiFormattingProposalResponse): boolean {
        if (!canFormatRules.value) {
            clearFormattingDraftState()
            formattingStatus.value = 'idle'
            return false
        }

        lastFormattingMergeMode =
            data.merge_mode ??
            lastFormattingMergeMode ??
            options.schema.value.ai?.formatting_merge_mode ??
            'merge'
        formattingProposal.value = data
        excludedFormattingRuleIds.value = new Set()
        const seededPreview = canImpactPreview.value ? (data.impact_preview ?? null) : null
        formattingImpactRecount.value = seededPreview
        impactPreviewStatus.value = seededPreview !== null ? 'ready' : 'idle'
        formattingError.value = null
        formattingErrorDetail.value = null
        formattingStatus.value = 'preview'
        if (data.transient === true && options.setEphemeralFormattingRules) {
            options.setDraftFormattingRules?.(null)
            options.setEphemeralFormattingRules(data.proposed_rules)
        } else {
            options.setEphemeralFormattingRules?.([])
            options.setDraftFormattingRules?.(formattingPreviewRules.value)
        }
        return true
    }

    async function submitAiFormatting(
        rawPrompt: string,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiFormattingProposalResponse | null> {
        formattingPrompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_conditional_formatting
        if (trimmed === '' || !canFormatRules.value || !endpoint) {
            return null
        }

        abortFormattingRequest()
        resetFormattingImpactRecount()
        const seq = formattingSeq
        const controller = new AbortController()
        formattingController = controller

        const mergeMode =
            requestOptions?.mergeMode ??
            options.schema.value.ai?.formatting_merge_mode ??
            'merge'
        lastFormattingMergeMode = mergeMode

        formattingStatus.value = 'loading'
        formattingError.value = null
        formattingErrorDetail.value = null
        excludedFormattingRuleIds.value = new Set()

        const existingRules = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const body: AiFormattingRequestPayload = {
            prompt: trimmed,
            merge_mode: mergeMode,
            existing_rules: existingRules,
        }

        try {
            const response = await options.httpClient.request<AiFormattingProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== formattingSeq || controller.signal.aborted) {
                return null
            }

            formattingController = null
            if (!hydrateFormattingProposal(response.data)) {
                return null
            }
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== formattingSeq || controller.signal.aborted) {
                return null
            }

            formattingController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingProposal.value = null
            excludedFormattingRuleIds.value = new Set()
            options.setDraftFormattingRules?.(null)
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function toggleProposedFormattingRule(ruleId: string): void {
        const next = new Set(excludedFormattingRuleIds.value)
        if (next.has(ruleId)) {
            next.delete(ruleId)
        } else {
            next.add(ruleId)
        }
        excludedFormattingRuleIds.value = next
        resetFormattingImpactRecount()
        const currentProposal = formattingProposal.value
        if (currentProposal !== null) {
            if (currentProposal.transient === true && options.setEphemeralFormattingRules) {
                const included = currentProposal.proposed_rules.filter(
                    (rule) => !next.has(rule.id),
                )
                options.setEphemeralFormattingRules(included)
            } else {
                options.setDraftFormattingRules?.(formattingPreviewRules.value)
            }
        }
    }

    async function recountFormattingImpact(
        rules: readonly ConditionalFormattingRule[],
    ): Promise<AiProposalImpactPreview | null> {
        const endpoint = options.endpoints.value.ai_impact_preview
        if (!canImpactPreview.value || !canFormatRules.value || !endpoint || rules.length === 0) {
            return null
        }

        abortImpactPreviewRequest()
        const seq = impactPreviewSeq
        const controller = new AbortController()
        impactPreviewController = controller
        impactPreviewStatus.value = 'loading'

        const body: AiImpactPreviewRequestPayload = {
            kind: 'conditional_formatting',
            state: toNonPaginatedQueryState(options.queryState.value),
            rules,
        }

        try {
            const response = await options.httpClient.request<AiImpactPreviewResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== impactPreviewSeq || controller.signal.aborted) {
                return null
            }

            impactPreviewController = null
            if (!canImpactPreview.value || !canFormatRules.value) {
                resetFormattingImpactRecount()
                return null
            }
            const preview = response.data.impact_preview ?? null
            formattingImpactRecount.value = preview
            impactPreviewStatus.value = preview !== null ? 'ready' : 'idle'
            return preview
        } catch (err) {
            if (isAbortError(err) || seq !== impactPreviewSeq || controller.signal.aborted) {
                return null
            }

            impactPreviewController = null
            if (!canImpactPreview.value || !canFormatRules.value) {
                resetFormattingImpactRecount()
                return null
            }
            formattingImpactRecount.value = null
            impactPreviewStatus.value = 'error'
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
            return null
        }
    }

    async function saveAiFormattingProposal(): Promise<boolean> {
        const currentProposal = formattingProposal.value
        if (!currentProposal || !options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        const committedSnapshot = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const rulesToSave = formattingPreviewRules.value.map(stripTransientFormattingRule)
        const priorUndoSnapshot = previousFormattingRulesSnapshot.value
        const priorSavedProposalId = lastSavedFormattingProposalId.value
        const epoch = formattingEpoch

        formattingStatus.value = 'saving'
        formattingError.value = null
        formattingErrorDetail.value = null

        try {
            await options.saveFormattingRules(rulesToSave)
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = committedSnapshot
            lastSavedFormattingProposalId.value =
                typeof currentProposal.proposal_id === 'string' &&
                currentProposal.proposal_id.trim() !== ''
                    ? currentProposal.proposal_id
                    : null
            lastFormattingExplanation.value = currentProposal.explanation
            resetFormattingImpactRecount()
            formattingProposal.value = null
            excludedFormattingRuleIds.value = new Set()
            options.setDraftFormattingRules?.(null)
            options.setEphemeralFormattingRules?.([])
            formattingError.value = null
            formattingErrorDetail.value = null
            formattingStatus.value = 'saved'
            return true
        } catch (err) {
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = priorUndoSnapshot
            lastSavedFormattingProposalId.value = priorSavedProposalId
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'preview'
            options.onError?.(errObj)
            return false
        }
    }

    async function promoteTransientFormattingRules(
        rulesToPromote?: readonly ConditionalFormattingRule[],
    ): Promise<boolean> {
        if (!options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        if (formattingProposal.value !== null && formattingProposal.value.transient === true) {
            return saveAiFormattingProposal()
        }

        const sourceRules =
            rulesToPromote ?? options.getEphemeralFormattingRules?.() ?? []
        if (sourceRules.length === 0) {
            return false
        }

        const committedSnapshot = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const mergeMode = options.schema.value.ai?.formatting_merge_mode ?? 'merge'
        const maxRules = options.schema.value.conditional_formatting?.max_rules ?? 20
        const nextRules = mergeFormattingRulesForDraft({
            existingRules: committedSnapshot,
            incomingRules: sourceRules,
            mergeMode,
            maxRules,
        })

        const priorUndoSnapshot = previousFormattingRulesSnapshot.value
        const epoch = formattingEpoch
        formattingStatus.value = 'saving'
        formattingError.value = null
        formattingErrorDetail.value = null

        try {
            await options.saveFormattingRules(nextRules)
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = committedSnapshot
            options.setEphemeralFormattingRules?.([])
            formattingError.value = null
            formattingErrorDetail.value = null
            formattingStatus.value = 'saved'
            return true
        } catch (err) {
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = priorUndoSnapshot
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'idle'
            options.onError?.(errObj)
            return false
        }
    }

    function discardAiFormattingProposal(): void {
        abortFormattingRequest()
        clearFormattingDraftState(true)
        formattingStatus.value =
            previousFormattingRulesSnapshot.value !== null ? 'saved' : 'idle'
        if (proposal.value === null) {
            intentRoute.value = null
            intentRouteError.value = null
            intentRoutePartialFailures.value = []
            intentRouteStatus.value = 'idle'
        }
    }

    async function undoLastAiFormatting(): Promise<boolean> {
        const snapshot = previousFormattingRulesSnapshot.value
        if (!snapshot || !options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        const restored = cloneFormattingRules(snapshot)
        const epoch = formattingEpoch
        formattingStatus.value = 'saving'
        formattingError.value = null
        formattingErrorDetail.value = null

        try {
            await options.saveFormattingRules(restored)
            if (epoch !== formattingEpoch) {
                return false
            }
            clearFormattingDraftState(false)
            formattingStatus.value = 'idle'
            return true
        } catch (err) {
            if (epoch !== formattingEpoch) {
                return false
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'saved'
            options.onError?.(errObj)
            return false
        }
    }

    watch(canFormatRules, (allowed) => {
        if (!allowed) {
            resetFormattingState()
        }
    })

    watch(
        canImpactPreview,
        (allowed) => {
            if (!allowed) {
                resetFormattingImpactRecount()
            }
        },
        { flush: 'sync' },
    )

    watch(
        () => serializeQueryStateKey(toNonPaginatedQueryState(options.queryState.value)),
        (nextKey, prevKey) => {
            if (nextKey !== prevKey) {
                resetFormattingImpactRecount()
            }
        },
        { flush: 'sync' },
    )

    if (options.activeViewId) {
        watch(
            options.activeViewId,
            (nextViewId, prevViewId) => {
                if (nextViewId !== prevViewId) {
                    resetFormattingState()
                }
            },
            { flush: 'sync' },
        )
    }

    async function authorFormula(
        rawPrompt: string,
        requestOptions?: { existingFormula?: AiFormulaExistingDraft | null | undefined },
    ): Promise<AiFormulaProposalResponse | null> {
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_formula
        if (trimmed === '' || !canAuthorFormula.value || !endpoint) {
            return null
        }

        abortFormulaRequest()
        const seq = formulaSeq
        const controller = new AbortController()
        formulaController = controller

        formulaStatus.value = 'loading'
        formulaError.value = null
        formulaErrorDetail.value = null

        const currentState = options.queryState.value
        const body: AiFormulaRequestPayload = {
            prompt: trimmed,
            state: {
                ...toNonPaginatedQueryState(currentState),
                page: currentState.page,
                per_page: currentState.per_page,
            },
            ...(requestOptions?.existingFormula !== undefined
                ? { existing_formula: requestOptions.existingFormula }
                : {}),
        }

        try {
            const response = await options.httpClient.request<AiFormulaProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== formulaSeq || controller.signal.aborted) {
                return null
            }

            formulaController = null
            formulaProposal.value = response.data
            formulaError.value = null
            formulaErrorDetail.value = null
            formulaStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== formulaSeq || controller.signal.aborted) {
                return null
            }

            formulaController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            formulaError.value = primaryMessage
            formulaErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formulaStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearFormulaProposal(): void {
        abortFormulaRequest()
        formulaProposal.value = null
        formulaError.value = null
        formulaErrorDetail.value = null
        formulaStatus.value = 'idle'
    }

    async function saveFormulaProposal(input: SaveFormulaProposalInput): Promise<boolean> {
        const normalized: FormulaSaveSetPayload =
            'operation' in input && input.operation !== undefined
                ? input
                : {
                      ...input,
                      operation: 'save_formula_column',
                  }

        formulaError.value = null
        formulaErrorDetail.value = null

        try {
            if (options.saveFormulaColumn) {
                const saved = await options.saveFormulaColumn(normalized)
                return saved !== false
            }

            const setEndpoint = options.endpoints.value.set
            if (!setEndpoint) {
                return false
            }

            await options.httpClient.request({
                url: setEndpoint,
                method: 'POST',
                body: normalized,
                idempotencyKey: generateIdempotencyKey(),
            })
            return true
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            formulaError.value = primaryMessage
            formulaErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            options.onError?.(errObj)
            return false
        }
    }

    function clearOutlierInvestigation(): void {
        abortOutlierRequest()
        outlierInvestigation.value = null
        outlierError.value = null
        outlierErrorDetail.value = null
        outlierStatus.value = 'idle'
        activeOutlierCardId.value = null
    }

    function setWhatIfPrompt(value: string): void {
        whatIfPrompt.value = value
    }

    async function executeWhatIfRequest(
        body: AiWhatIfRequestPayload,
    ): Promise<AiWhatIfSimulationResponse | null> {
        const endpoint = options.endpoints.value.ai_what_if
        if (!canWhatIfSimulation.value || !endpoint) {
            return null
        }

        abortWhatIfRequest()
        const seq = whatIfSeq
        const controller = new AbortController()
        whatIfController = controller

        whatIfStatus.value = 'loading'
        whatIfError.value = null
        whatIfErrorDetail.value = null

        try {
            const response = await options.httpClient.request<AiWhatIfSimulationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            whatIfResult.value = response.data
            whatIfError.value = null
            whatIfErrorDetail.value = null
            whatIfStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            whatIfError.value = primaryMessage
            whatIfErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            whatIfStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function submitWhatIfSimulation(
        rawPrompt?: string,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (rawPrompt !== undefined) {
            whatIfPrompt.value = rawPrompt
        }
        const trimmed = whatIfPrompt.value.trim()
        if (trimmed === '' || !canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
        })
    }

    async function recalculateWhatIfSimulation(
        override: AiWhatIfSpecOverride,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (!canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            state: toNonPaginatedQueryState(options.queryState.value),
            spec_override: override,
        })
    }

    function applyWhatIfScopeToView(): boolean {
        const result = whatIfResult.value
        if (!result || !result.handoffs.filter_view.available) {
            return false
        }

        applySeq++
        abortPreviewRequest()
        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode: 'merge' | 'replace' =
            result.spec.scope_application === 'full_table' ? 'replace' : 'merge'

        const appliedPatch = buildAppliedPatch(
            result.spec.scope_patch,
            snapshot,
            new Set<string>(),
            mergeMode,
            options.schema.value,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        previousRowDrillDownSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedPinSummary.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        lastAppliedCompare.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value =
            result.explanation.trim() !== ''
                ? result.explanation
                : result.scenario_label.trim() !== ''
                  ? result.scenario_label
                  : null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        lastAppliedProposalId.value = null
        compareDifferencesOnly.value = false
        clearProposalUiState('applied')

        options.applyQueryState(appliedPatch)
        return true
    }

    function clearWhatIfSimulation(): void {
        abortWhatIfRequest()
        whatIfResult.value = null
        whatIfError.value = null
        whatIfErrorDetail.value = null
        whatIfStatus.value = 'idle'
    }

    function applyApprovalTriageChip(chip: AiApprovalFilterChip): void {
        commitAppliedAiPatch(chip.patch, {
            excluded: new Set(),
            mergeMode: chip.merge_mode,
            explanation: chip.label,
            triageChipId: chip.id,
        })
    }

    async function handoffApprovalTriageToBulkReview(
        handoff: AiApprovalReviewHandoff,
    ): Promise<void> {
        if (handoff.mode === 'feat14_confirm_modal') {
            if (options.requestActionProposalFromTriage) {
                triageError.value = null
                triageErrorDetail.value = null
                try {
                    await options.requestActionProposalFromTriage(handoff)
                    triageHandoffNotice.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.triage_handoff_modal_notice',
                        { action: handoff.action_label },
                    )
                } catch (err) {
                    if (isAbortError(err)) {
                        return
                    }
                    const errObj = err instanceof Error ? err : new Error(String(err))
                    const primaryMessage = formatAiError(err)
                    triageError.value = primaryMessage
                    triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
                    options.onError?.(errObj)
                }
                return
            }

            const rawEndpoints = options.endpoints.value as unknown as Record<string, unknown>
            const proposeEndpoint =
                typeof rawEndpoints['ai_action_propose'] === 'string' &&
                rawEndpoints['ai_action_propose'].trim() !== ''
                    ? rawEndpoints['ai_action_propose'].trim()
                    : null

            if (proposeEndpoint !== null) {
                abortHandoffRequest()
                const seq = handoffSeq
                const controller = new AbortController()
                handoffController = controller
                triageError.value = null
                triageErrorDetail.value = null

                try {
                    await options.httpClient.request({
                        url: proposeEndpoint,
                        method: 'POST',
                        body: {
                            triage_handoff_token: handoff.triage_handoff_token,
                            target_query: handoff.target_query,
                        },
                        signal: controller.signal,
                    })

                    if (seq !== handoffSeq || controller.signal.aborted) {
                        return
                    }

                    handoffController = null
                    triageHandoffNotice.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.triage_handoff_modal_notice',
                        { action: handoff.action_label },
                    )
                } catch (err) {
                    if (isAbortError(err) || seq !== handoffSeq || controller.signal.aborted) {
                        return
                    }
                    handoffController = null
                    const errObj = err instanceof Error ? err : new Error(String(err))
                    const primaryMessage = formatAiError(err)
                    triageError.value = primaryMessage
                    triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
                    options.onError?.(errObj)
                }
                return
            }
        }

        commitAppliedAiPatch(handoff.target_query, {
            excluded: new Set(),
            mergeMode: 'merge',
            explanation: handoff.cta_label,
            triageChipId: null,
        })
        triageError.value = null
        triageErrorDetail.value = null
        triageHandoffNotice.value = translate(
            options.schema.value,
            options.pluginTranslator,
            'ai.triage_handoff_filter_notice',
            { action: handoff.action_label },
        )
    }

    function clearApprovalTriage(): void {
        abortTriageRequest()
        abortHandoffRequest()
        triage.value = null
        triageError.value = null
        triageErrorDetail.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        triageStatus.value = 'idle'
    }

    async function executeDiagnosticRequest(
        body: AiDiagnosticRequestPayload,
    ): Promise<AiDiagnosticResponse | null> {
        const endpoint = options.endpoints.value.ai_diagnose
        if (!canDiagnose.value || !endpoint) {
            return null
        }

        abortDiagnosticRequest()
        const seq = diagnosticSeq
        const controller = new AbortController()
        diagnosticController = controller

        diagnosticStatus.value = 'loading'
        diagnosticError.value = null
        diagnosticErrorDetail.value = null

        try {
            const response = await options.httpClient.request<AiDiagnosticResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== diagnosticSeq || controller.signal.aborted) {
                return null
            }

            diagnosticController = null
            diagnosticResult.value = response.data
            diagnosticError.value = null
            diagnosticErrorDetail.value = null
            diagnosticStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== diagnosticSeq || controller.signal.aborted) {
                return null
            }

            diagnosticController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'diagnose')
            diagnosticResult.value = null
            diagnosticError.value = primaryMessage
            diagnosticErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            diagnosticStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function diagnoseMissingRecord(
        promptOrLookup: string | AiDiagnosticLookupClause[],
    ): Promise<AiDiagnosticResponse | null> {
        if (typeof promptOrLookup === 'string') {
            const trimmed = promptOrLookup.trim()
            if (trimmed === '') {
                return null
            }
            return executeDiagnosticRequest({
                mode: 'missing_record',
                prompt: trimmed,
                state: toNonPaginatedQueryState(options.queryState.value),
            })
        }

        if (promptOrLookup.length === 0) {
            return null
        }

        return executeDiagnosticRequest({
            mode: 'missing_record',
            lookup: promptOrLookup,
            state: toNonPaginatedQueryState(options.queryState.value),
        })
    }

    async function diagnoseActionEligibility(params: {
        rowKeys: string[]
        actionKey?: string | null | undefined
        actionScope?: AiDiagnosticActionScope | null | undefined
        prompt?: string | null | undefined
        selectAllMatching?: boolean | undefined
    }): Promise<AiDiagnosticResponse | null> {
        const trimmedPrompt = params.prompt?.trim() ?? ''
        if (params.rowKeys.length === 0 && trimmedPrompt === '') {
            return null
        }

        const body: AiDiagnosticRequestPayload = {
            mode: 'action_eligibility',
            row_keys: params.rowKeys,
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(params.actionKey !== undefined && params.actionKey !== null
                ? { action_key: params.actionKey }
                : {}),
            ...(params.actionScope !== undefined && params.actionScope !== null
                ? { action_scope: params.actionScope }
                : {}),
            ...(trimmedPrompt !== '' ? { prompt: trimmedPrompt } : {}),
            ...(params.selectAllMatching !== undefined
                ? { select_all_matching: params.selectAllMatching }
                : {}),
        }

        return executeDiagnosticRequest(body)
    }

    async function diagnosePrompt(
        rawPrompt: string,
        selectedRowKeys?: string[],
    ): Promise<AiDiagnosticResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const hasRowKeys = Boolean(selectedRowKeys && selectedRowKeys.length > 0)
        if (trimmed === '' && !hasRowKeys) {
            return null
        }

        const body: AiDiagnosticRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmed !== '' ? { prompt: trimmed } : {}),
            ...(hasRowKeys && selectedRowKeys ? { row_keys: selectedRowKeys } : {}),
        }

        return executeDiagnosticRequest(body)
    }

    function applyDiagnosticRemediation(remediation: AiDiagnosticRemediation): void {
        diagnosticError.value = null
        diagnosticErrorDetail.value = null

        if (remediation.kind === 'query_patch' && remediation.query_patch !== null) {
            applySeq++
            abortPreviewRequest()
            const snapshot = cloneQueryState(options.queryState.value)
            const nextPatch = buildDiagnosticQueryPatch(remediation.query_patch, snapshot)

            hasNonTurnAppliedSnapshot = true
            previousStateSnapshot.value = snapshot
            previousUiSnapshot.value = null
            previousRowPinningSnapshot.value = null
            previousRowDrillDownSnapshot.value = null
            previousChartSnapshot.value = null
            lastAppliedPinSummary.value = null
            lastAppliedCompare.value = null
            activeOutlierCardId.value = null
            lastAppliedExplanation.value = remediation.label
            lastAppliedDrillDownSummary.value = null
            lastAppliedTriageChipId.value = null
            triageHandoffNotice.value = null
            lastAppliedLocale.value = null
            lastAppliedDir.value = null
            lastAppliedProposalId.value = null
            compareDifferencesOnly.value = false
            clearProposalUiState('applied')

            options.applyQueryState(nextPatch)
            return
        }

        if (remediation.kind === 'selection_patch' && remediation.selection_patch !== null) {
            options.applySelectionPatch?.(remediation.selection_patch)
        }
    }

    function clearDiagnostics(): void {
        abortDiagnosticRequest()
        diagnosticResult.value = null
        diagnosticError.value = null
        diagnosticErrorDetail.value = null
        diagnosticStatus.value = 'idle'
    }

    function buildPromptItemUrl(templateId: string): string | null {
        const template = options.endpoints.value.ai_prompt_item
        if (!template) {
            return null
        }
        return template.replace(/\{promptId\}|%7BpromptId%7D/gi, encodeURIComponent(templateId))
    }

    async function loadPromptLibrary(
        force = false,
    ): Promise<readonly AiPromptTemplateSchema[]> {
        const endpoint = options.endpoints.value.ai_prompts
        if (!canPromptLibrary.value || !endpoint) {
            return []
        }

        const sig = currentSchemaSignature.value
        if (!force && loadedPromptSchemaKey === sig && promptLibraryStatus.value === 'ready') {
            return promptTemplates.value
        }

        if (
            !force &&
            inFlightPromptLibraryPromise !== null &&
            inFlightPromptLibrarySchemaKey === sig
        ) {
            return inFlightPromptLibraryPromise
        }

        abortPromptLibraryRequest()
        const seq = promptLibrarySeq
        const controller = new AbortController()
        promptLibraryController = controller

        promptLibraryStatus.value = 'loading'
        promptLibraryError.value = null

        const requestPromise = (async (): Promise<readonly AiPromptTemplateSchema[]> => {
            try {
                const response = await options.httpClient.request<AiPromptLibraryListResponse>({
                    url: endpoint,
                    method: 'GET',
                    signal: controller.signal,
                })

                if (seq !== promptLibrarySeq || controller.signal.aborted) {
                    return promptTemplates.value
                }

                promptLibraryController = null
                loadedPromptSchemaKey = sig
                promptTemplates.value = sortPromptTemplatesList(response.data.prompts)
                promptOwnedCount.value = response.data.owned_count
                promptLibraryError.value = null
                promptLibraryStatus.value = 'ready'

                if (
                    activePromptTemplateId.value !== null &&
                    !promptTemplates.value.some((tpl) => tpl.id === activePromptTemplateId.value)
                ) {
                    activePromptTemplateId.value = null
                }

                return promptTemplates.value
            } catch (err) {
                if (isAbortError(err) || seq !== promptLibrarySeq || controller.signal.aborted) {
                    return promptTemplates.value
                }

                promptLibraryController = null
                const errObj = err instanceof Error ? err : new Error(String(err))
                promptLibraryError.value = formatAiError(err)
                promptLibraryStatus.value = 'error'
                options.onError?.(errObj)
                return promptTemplates.value
            } finally {
                if (seq === promptLibrarySeq) {
                    inFlightPromptLibraryPromise = null
                    inFlightPromptLibrarySchemaKey = null
                }
            }
        })()

        inFlightPromptLibraryPromise = requestPromise
        inFlightPromptLibrarySchemaKey = sig
        return requestPromise
    }

    function selectPromptTemplate(templateId: string | null): void {
        activePromptTemplateId.value = templateId
    }

    async function runPromptTemplate(
        template: AiPromptTemplateSchema,
        params: Record<string, string | number | null>,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiQueryProposalResponse<TCells> | AiSummaryResponse | null> {
        if (template.target === 'summarize') {
            const endpoint = options.endpoints.value.ai_summarize
            if (!canSummarize.value || !endpoint) {
                return null
            }

            abortSummaryRequest()
            const seq = summarySeq
            const controller = new AbortController()
            summaryController = controller

            summaryStatus.value = 'loading'
            summaryError.value = null
            summaryErrorDetail.value = null
            summaryBudgetExceeded.value = null

            const { validatePromptParams } = await import('../utils/aiPromptTemplates')
            if (seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            const maxPromptLength = options.schema.value.ai?.max_prompt_length ?? 500
            const validation = validatePromptParams(template, params, maxPromptLength)
            if (!validation.valid) {
                summaryController = null
                const firstErr =
                    Object.values(validation.errors)[0] ??
                    translate(options.schema.value, options.pluginTranslator, 'errors.generic')
                summaryError.value = firstErr
                summaryErrorDetail.value = null
                summaryStatus.value = 'error'
                return null
            }

            const body: AiSummaryRequestPayload = {
                state: toNonPaginatedQueryState(options.queryState.value),
                template_id: template.id,
                template_params: sanitizeTemplateParamsObject(params),
            }
            return executeAiSummaryRequest(endpoint, body, seq, controller)
        }

        const endpoint = options.endpoints.value.ai_query
        if (!canSubmitWithIntent('auto') || !endpoint) {
            return null
        }

        abortQueryRequest()
        abortPreviewRequest()
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ??
            template.merge_mode ??
            options.schema.value.ai?.merge_mode ??
            'merge'
        lastProposalMergeMode = mergeMode

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        excludedChipKeys.value = new Set()
        chosenClarificationOptionIds.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        chartPreviewError.value = null
        stagedChartFilters.value = {}

        const { validatePromptParams } = await import('../utils/aiPromptTemplates')
        if (seq !== querySeq || controller.signal.aborted) {
            return null
        }

        const maxPromptLength = options.schema.value.ai?.max_prompt_length ?? 500
        const validation = validatePromptParams(template, params, maxPromptLength)
        if (!validation.valid) {
            queryController = null
            const firstErr =
                Object.values(validation.errors)[0] ??
                translate(options.schema.value, options.pluginTranslator, 'errors.generic')
            proposal.value = null
            queryError.value = firstErr
            queryErrorDetail.value = null
            queryStatus.value = 'error'
            return null
        }

        prompt.value = validation.rendered
        lastSubmittedPrompt = validation.rendered
        const linkedTables = linkedTargetTables.value.slice(0, 10)
        const body: AiQueryRequestPayload = {
            template_id: template.id,
            template_params: sanitizeTemplateParamsObject(params),
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(canRowDrillDown.value && linkedTables.length > 0
                ? { linked_tables: linkedTables }
                : {}),
        }
        return executeAiQueryRequest(endpoint, body, mergeMode, seq, controller)
    }

    async function savePromptTemplate(
        payload: AiPromptSavePayload,
    ): Promise<AiPromptTemplateSchema | null> {
        const endpoint = options.endpoints.value.ai_prompts
        if (!canSavePrompts.value || !endpoint) {
            return null
        }
        if (hasDangerousPayloadKeys(payload)) {
            promptLibraryError.value = 'Invalid parameter key.'
            return null
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptMutationResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const created = response.data.prompt
            promptTemplates.value = sortPromptTemplatesList([
                ...promptTemplates.value.filter((item) => item.id !== created.id),
                created,
            ])
            promptOwnedCount.value += 1
            promptLibraryStatus.value = 'ready'
            return created
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return null
        }
    }

    async function updatePromptTemplate(
        templateId: string,
        payload: Partial<AiPromptSavePayload>,
    ): Promise<AiPromptTemplateSchema | null> {
        const endpoint = buildPromptItemUrl(templateId)
        if (!canPromptLibrary.value || !endpoint) {
            return null
        }
        if (hasDangerousPayloadKeys(payload)) {
            promptLibraryError.value = 'Invalid parameter key.'
            return null
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptMutationResponse>({
                url: endpoint,
                method: 'PATCH',
                body: payload,
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const updated = response.data.prompt
            promptTemplates.value = sortPromptTemplatesList(
                promptTemplates.value.some((item) => item.id === updated.id)
                    ? promptTemplates.value.map((item) =>
                          item.id === updated.id ? updated : item,
                      )
                    : [...promptTemplates.value, updated],
            )
            promptLibraryStatus.value = 'ready'
            return updated
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return null
        }
    }

    async function deletePromptTemplate(templateId: string): Promise<boolean> {
        const endpoint = buildPromptItemUrl(templateId)
        if (!canPromptLibrary.value || !endpoint) {
            return false
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptDeleteResponse>({
                url: endpoint,
                method: 'DELETE',
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return false
            }

            promptMutationController = null
            const deletedId = response.data.deleted_id || templateId
            const existing = promptTemplates.value.find((item) => item.id === deletedId)
            promptTemplates.value = promptTemplates.value.filter(
                (item) => item.id !== deletedId,
            )
            if (activePromptTemplateId.value === deletedId) {
                activePromptTemplateId.value = null
            }
            if (existing && existing.source !== 'code') {
                promptOwnedCount.value = Math.max(0, promptOwnedCount.value - 1)
            }
            return true
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return false
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return false
        }
    }

    function sendAiFeedback(
        proposalId: string | null | undefined,
        outcome: AiProposalOutcome,
    ): void {
        const endpoint = options.endpoints.value.ai_feedback ?? null
        const trimmedId = typeof proposalId === 'string' ? proposalId.trim() : ''
        if (!options.schema.value.capabilities?.ai_feedback || !endpoint || trimmedId === '') {
            return
        }

        // Fire-and-forget: never blocks apply/undo/discard, never surfaces an error toast.
        try {
            void Promise.resolve(
                options.httpClient.request({
                    url: endpoint,
                    method: 'POST',
                    body: { proposal_id: trimmedId, outcome },
                }),
            ).catch(() => undefined)
        } catch {
            // Swallow synchronous client throws so feedback never interrupts user actions.
        }
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortCompoundRequest()
        abortPreviewRequest()
        abortAllChartResolves()
        abortSummaryRequest()
        abortImportRequest()
        abortActionProposeRequest()
        abortActionItemsRequest()
        abortBatchEditRequest()
        abortFormattingRequest()
        abortImpactPreviewRequest()
        abortFormulaRequest()
        abortSavedViewRequest()
        abortQuickCreateRequest()
        abortOutlierRequest()
        abortWhatIfRequest()
        abortTriageRequest()
        abortHandoffRequest()
        abortDiagnosticRequest()
        abortIntentRouteRequest()
        abortPromptLibraryRequest()
        abortPromptMutationRequest()

        if (intentRouteStatus.value === 'loading') {
            intentRouteStatus.value = intentRoute.value !== null ? 'ready' : 'idle'
        }

        if (chartPreviewStatus.value === 'loading') {
            chartPreviewStatus.value = 'idle'
            chartPreviewError.value = null
        }
        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : hasAppliedUndoSnapshot()
                      ? 'applied'
                      : 'idle'
        }
        if (compoundStatus.value === 'loading') {
            compoundStatus.value =
                compoundProposal.value !== null
                    ? 'proposal'
                    : lastAppliedCompound.value !== null
                      ? 'applied'
                      : 'idle'
        }
        if (summaryStatus.value === 'loading') {
            summaryStatus.value = summary.value !== null ? 'ready' : 'idle'
        }
        if (importAssistStatus.value === 'loading') {
            importAssistStatus.value = importAssist.value !== null ? 'ready' : 'idle'
        }
        if (
            actionProposalStatus.value === 'proposing' ||
            actionProposalStatus.value === 'loading_items' ||
            actionProposalStatus.value === 'refreshing'
        ) {
            actionProposalStatus.value = actionProposal.value !== null ? 'ready' : 'idle'
        }
        if (batchEditStatus.value === 'loading') {
            batchEditStatus.value = batchEditResult.value !== null ? 'staged' : 'idle'
        }
        if (formattingStatus.value === 'loading') {
            formattingStatus.value =
                formattingProposal.value !== null
                    ? 'preview'
                    : previousFormattingRulesSnapshot.value !== null
                      ? 'saved'
                      : 'idle'
        }
        if (impactPreviewStatus.value === 'loading') {
            impactPreviewStatus.value = formattingImpactRecount.value !== null ? 'ready' : 'idle'
        }
        if (formulaStatus.value === 'loading') {
            formulaStatus.value = formulaProposal.value !== null ? 'ready' : 'idle'
        }
        if (savedViewStatus.value === 'loading') {
            savedViewStatus.value = savedViewProposal.value !== null ? 'proposal' : 'idle'
        }
        if (quickCreateStatus.value === 'loading') {
            quickCreateStatus.value = quickCreateProposal.value !== null ? 'ready' : 'idle'
        }
        if (outlierStatus.value === 'loading') {
            outlierStatus.value = outlierInvestigation.value !== null ? 'ready' : 'idle'
        }
        if (whatIfStatus.value === 'loading') {
            whatIfStatus.value = whatIfResult.value !== null ? 'ready' : 'idle'
        }
        if (triageStatus.value === 'loading') {
            triageStatus.value = triage.value !== null ? 'ready' : 'idle'
        }
        if (diagnosticStatus.value === 'loading') {
            diagnosticStatus.value = diagnosticResult.value !== null ? 'ready' : 'idle'
        }
        if (promptLibraryStatus.value === 'loading') {
            promptLibraryStatus.value = loadedPromptSchemaKey !== null ? 'ready' : 'idle'
        }
    }

    function hydrateActionProposal(data: AiActionProposalResponse): void {
        isSyncingActionInputs = true
        try {
            const nextValues = buildProposalInputValues(data)
            const nextChecked = buildProposalCheckedFields(data)
            prevInputValuesSnapshot = { ...nextValues }
            actionInputValues.value = nextValues
            actionCheckedFields.value = nextChecked
        } finally {
            isSyncingActionInputs = false
        }

        actionProposal.value = data
        actionInputErrors.value = normalizeActionFieldErrors(
            data.input_errors ?? {},
            data.is_bulk_edit,
        )
        actionDeselectedKeys.value = new Set()
        actionSelectedRowKey.value =
            data.scope === 'row' &&
            !data.requires_row_choice &&
            data.affected_items.rows.length === 1
                ? (data.affected_items.rows[0]?._key ?? null)
                : null
        actionItemsSearch.value = data.affected_items.meta.search ?? ''
        actionItemsPerPage.value = data.affected_items.meta.per_page || 25
        actionDrift.value = null
        actionDangerAcknowledged.value = false
        actionDangerPhraseInput.value = ''
        actionProposalError.value = null
        actionProposalStatus.value = 'ready'
        options.closeActionDialog?.()
    }

    async function proposeAiAction(
        rawPrompt: string,
        opts?: { contextRowKey?: string | null; includeSelection?: boolean },
    ): Promise<AiActionProposalResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_action_propose
        if (trimmed === '' || !canProposeAction.value || !endpoint) {
            return null
        }

        abortActionProposeRequest()
        abortActionItemsRequest()
        const seq = actionProposeSeq
        const controller = new AbortController()
        actionProposeController = controller

        actionProposalStatus.value = 'proposing'
        actionProposalError.value = null
        actionDrift.value = null

        const stateSnapshot = toNonPaginatedQueryState(options.queryState.value)
        const currentSelection = options.getSelection?.()
        const hasActiveTableSelection = Boolean(
            currentSelection &&
                (currentSelection.select_all_matching || currentSelection.keys.length > 0),
        )
        const shouldIncludeSelection =
            opts?.includeSelection === true ||
            (opts?.includeSelection === undefined && hasActiveTableSelection)

        lastProposedQueryState = stateSnapshot
        lastProposedSelection = shouldIncludeSelection && currentSelection
            ? {
                  keys: [...currentSelection.keys],
                  excluded_keys: [...currentSelection.excluded_keys],
                  select_all_matching: currentSelection.select_all_matching,
                  ...(currentSelection.cohort !== undefined
                      ? { cohort: currentSelection.cohort }
                      : {}),
              }
            : null

        const body: AiActionProposeRequestPayload = {
            prompt: trimmed,
            state: stateSnapshot,
            page: 1,
            per_page: actionItemsPerPage.value,
            ...(opts?.contextRowKey !== undefined && opts.contextRowKey !== null && opts.contextRowKey !== ''
                ? { context_row_key: opts.contextRowKey }
                : {}),
            ...(shouldIncludeSelection && currentSelection
                ? {
                      selection: {
                          keys: currentSelection.select_all_matching ? [] : [...currentSelection.keys],
                          excluded_keys: currentSelection.select_all_matching
                              ? [...currentSelection.excluded_keys]
                              : [],
                          select_all_matching: currentSelection.select_all_matching,
                      },
                  }
                : {}),
        }

        try {
            const data = await callAiProposeEndpoint(endpoint, body, controller.signal)
            if (seq !== actionProposeSeq || controller.signal.aborted) {
                return null
            }

            actionProposeController = null
            hydrateActionProposal(data)
            return data
        } catch (err) {
            if (isAbortError(err) || seq !== actionProposeSeq || controller.signal.aborted) {
                return null
            }

            actionProposeController = null
            actionProposalError.value = formatAiError(err, 'action')
            actionProposalStatus.value = 'error'
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
            return null
        }
    }

    async function fetchAiActionItemsPage(
        page: number,
        opts?: { search?: string; perPage?: number },
    ): Promise<void> {
        const current = actionProposal.value
        const endpoint = options.endpoints.value.ai_action_items
        if (!current || !endpoint || actionProposalStatus.value === 'submitting') {
            return
        }

        const nextSearch = opts?.search !== undefined ? opts.search : actionItemsSearch.value
        const nextPerPage = opts?.perPage !== undefined ? opts.perPage : actionItemsPerPage.value
        actionItemsSearch.value = nextSearch
        actionItemsPerPage.value = nextPerPage

        abortActionItemsRequest()
        const seq = actionItemsSeq
        const controller = new AbortController()
        actionItemsController = controller

        actionProposalStatus.value = 'loading_items'
        actionProposalError.value = null

        const body: AiActionItemsRequestPayload = {
            ai_action_token: current.ai_action_token,
            page: Math.max(1, Math.floor(page)),
            per_page: nextPerPage,
            search: nextSearch,
        }

        try {
            const res = await callAiItemsEndpoint(endpoint, body, controller.signal)
            if (seq !== actionItemsSeq || controller.signal.aborted || !actionProposal.value) {
                return
            }

            actionItemsController = null
            actionProposal.value = {
                ...actionProposal.value,
                affected_items: res.affected_items,
                ...(res.ai_action_token !== undefined ? { ai_action_token: res.ai_action_token } : {}),
                ...(res.impact_token !== undefined ? { impact_token: res.impact_token } : {}),
                ...(res.expires_at !== undefined ? { expires_at: res.expires_at } : {}),
                ...(res.state_hash !== undefined ? { state_hash: res.state_hash } : {}),
            }
            actionProposalStatus.value = 'ready'
        } catch (err) {
            if (isAbortError(err) || seq !== actionItemsSeq || controller.signal.aborted) {
                return
            }

            actionItemsController = null
            if (
                err instanceof TableHttpError &&
                (err.isSelectionDrift ||
                    err.isAiActionExpired ||
                    err.isPreviewStale ||
                    err.isRowLocked)
            ) {
                actionDrift.value = extractActionDriftState(err)
                actionProposalStatus.value = 'ready'
                return
            }

            actionProposalError.value = formatAiError(err, 'action')
            actionProposalStatus.value = 'ready'
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
        }
    }

    async function refreshAiActionProposal(): Promise<void> {
        const current = actionProposal.value
        const endpoint = options.endpoints.value.ai_action_items
        if (!current || !endpoint || actionProposalStatus.value === 'submitting') {
            return
        }

        abortActionItemsRequest()
        const seq = actionItemsSeq
        const controller = new AbortController()
        actionItemsController = controller

        actionProposalStatus.value = 'refreshing'
        actionProposalError.value = null

        const formattedInput = buildActionFieldInput(
            current.fields,
            current.is_bulk_edit,
            actionInputValues.value,
            actionCheckedFields.value,
        )
        const targetPage =
            actionDrift.value !== null ? 1 : current.affected_items.meta.page || 1

        const sentDeselected =
            current.scope === 'bulk' ? new Set(actionDeselectedKeys.value) : new Set<string>()
        const sentSelectedRowKey =
            current.scope === 'row' &&
            actionSelectedRowKey.value !== null &&
            actionSelectedRowKey.value !== ''
                ? actionSelectedRowKey.value
                : null

        const body: AiActionItemsRequestPayload = {
            ai_action_token: current.ai_action_token,
            page: targetPage,
            per_page: actionItemsPerPage.value,
            search: actionItemsSearch.value,
            refresh: true,
            input: formattedInput,
            ...(current.scope === 'bulk' && sentDeselected.size > 0
                ? { excluded_keys: Array.from(sentDeselected) }
                : {}),
            ...(sentSelectedRowKey !== null ? { selected_row_key: sentSelectedRowKey } : {}),
        }

        try {
            const res = await callAiItemsEndpoint(endpoint, body, controller.signal)
            if (seq !== actionItemsSeq || controller.signal.aborted || !actionProposal.value) {
                return
            }

            actionItemsController = null
            const base = actionProposal.value
            const nextEligibleCount = res.eligible_count ?? base.eligible_count
            const nextRequiresRowChoice =
                base.scope === 'row' ? nextEligibleCount > 1 : base.requires_row_choice

            actionProposal.value = {
                ...base,
                affected_items: res.affected_items,
                eligible_count: nextEligibleCount,
                requires_row_choice: nextRequiresRowChoice,
                ...(res.ai_action_token !== undefined ? { ai_action_token: res.ai_action_token } : {}),
                ...(res.impact_token !== undefined ? { impact_token: res.impact_token } : {}),
                ...(res.expires_at !== undefined ? { expires_at: res.expires_at } : {}),
                ...(res.state_hash !== undefined ? { state_hash: res.state_hash } : {}),
                ...(res.skipped_count !== undefined ? { skipped_count: res.skipped_count } : {}),
                ...(res.skipped_reasons !== undefined ? { skipped_reasons: res.skipped_reasons } : {}),
                ...(res.impacts !== undefined ? { impacts: res.impacts } : {}),
                ...(res.warnings !== undefined ? { warnings: res.warnings } : {}),
                ...(res.blockers !== undefined ? { blockers: res.blockers } : {}),
                ...(res.input_errors !== undefined ? { input_errors: res.input_errors } : {}),
                ...(res.can_execute !== undefined ? { can_execute: res.can_execute } : {}),
                ...(res.will_queue !== undefined ? { will_queue: res.will_queue } : {}),
            }

            if (res.input_errors !== undefined) {
                actionInputErrors.value = normalizeActionFieldErrors(
                    res.input_errors,
                    base.is_bulk_edit,
                )
            }

            const itemsMeta = res.affected_items.meta
            const visibleRowKeys =
                itemsMeta.page === 1 &&
                itemsMeta.last_page === 1 &&
                itemsMeta.search.trim() === ''
                    ? new Set(res.affected_items.rows.map((row) => row._key))
                    : null

            if (base.scope === 'bulk') {
                if (nextEligibleCount <= 0) {
                    actionDeselectedKeys.value = new Set()
                } else {
                    const serverValidExcluded =
                        res.excluded_keys !== undefined ? new Set(res.excluded_keys) : null
                    const nextDeselected = new Set<string>()
                    for (const key of actionDeselectedKeys.value) {
                        if (
                            serverValidExcluded !== null &&
                            sentDeselected.has(key) &&
                            !serverValidExcluded.has(key)
                        ) {
                            continue
                        }
                        if (visibleRowKeys !== null && !visibleRowKeys.has(key)) {
                            continue
                        }
                        nextDeselected.add(key)
                    }
                    actionDeselectedKeys.value = nextDeselected
                }
            } else if (base.scope === 'row') {
                if (nextEligibleCount <= 0) {
                    actionSelectedRowKey.value = null
                } else if (!nextRequiresRowChoice && res.affected_items.rows.length === 1) {
                    actionSelectedRowKey.value = res.affected_items.rows[0]?._key ?? null
                } else if (
                    actionSelectedRowKey.value !== null &&
                    actionSelectedRowKey.value !== ''
                ) {
                    const currentSelected = actionSelectedRowKey.value
                    const failedServerCheck =
                        res.selected_row_valid === false &&
                        currentSelected === sentSelectedRowKey
                    const missingFromFullPage =
                        visibleRowKeys !== null && !visibleRowKeys.has(currentSelected)
                    if (failedServerCheck || missingFromFullPage) {
                        actionSelectedRowKey.value = null
                    }
                }
            }

            actionDrift.value = null
            actionProposalStatus.value = 'ready'
        } catch (err) {
            if (isAbortError(err) || seq !== actionItemsSeq || controller.signal.aborted) {
                return
            }

            actionItemsController = null
            if (
                err instanceof TableHttpError &&
                (err.isSelectionDrift ||
                    err.isAiActionExpired ||
                    err.isPreviewStale ||
                    err.isRowLocked)
            ) {
                actionDrift.value = extractActionDriftState(err)
                actionProposalStatus.value = 'ready'
                return
            }

            actionProposalError.value = formatAiError(err, 'action')
            actionProposalStatus.value = 'ready'
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
        }
    }

    function toggleAiActionRow(rowKey: string): void {
        const current = actionProposal.value
        if (!current || current.scope !== 'bulk') {
            return
        }
        const next = new Set(actionDeselectedKeys.value)
        if (next.has(rowKey)) {
            next.delete(rowKey)
        } else {
            next.add(rowKey)
        }
        actionDeselectedKeys.value = next
    }

    function toggleAiActionPageSelection(selectAllOnPage: boolean): void {
        const current = actionProposal.value
        if (!current || current.scope !== 'bulk') {
            return
        }
        const next = new Set(actionDeselectedKeys.value)
        for (const row of current.affected_items.rows) {
            if (selectAllOnPage) {
                next.delete(row._key)
            } else {
                next.add(row._key)
            }
        }
        actionDeselectedKeys.value = next
    }

    function resetAiActionDeselections(): void {
        actionDeselectedKeys.value = new Set()
    }

    function selectAiActionSingleRow(rowKey: string): void {
        if (!actionProposal.value || actionProposal.value.scope !== 'row') {
            return
        }
        actionSelectedRowKey.value = rowKey
    }

    async function validateAiActionField(fieldName: string): Promise<void> {
        const current = actionProposal.value
        if (!current || !options.validateActionFieldWithPrecognition) {
            return
        }
        const payload = buildAiActionExecutionPayload(current)
        await options.validateActionFieldWithPrecognition({
            fieldName,
            isBulkEdit: current.is_bulk_edit,
            payload,
            currentErrors: actionInputErrors.value,
            onUpdateErrors: (next) => {
                actionInputErrors.value = next
            },
        })
    }

    function dismissAiActionProposal(): void {
        abortActionProposeRequest()
        abortActionItemsRequest()
        actionProposal.value = null
        actionProposalStatus.value = 'idle'
        actionProposalError.value = null
        isSyncingActionInputs = true
        try {
            prevInputValuesSnapshot = {}
            actionInputValues.value = {}
            actionCheckedFields.value = {}
        } finally {
            isSyncingActionInputs = false
        }
        actionInputErrors.value = {}
        actionDeselectedKeys.value = new Set()
        actionSelectedRowKey.value = null
        actionItemsSearch.value = ''
        actionItemsPerPage.value = 25
        actionDrift.value = null
        actionDangerAcknowledged.value = false
        actionDangerPhraseInput.value = ''
        lastProposedQueryState = null
        lastProposedSelection = null
    }

    async function confirmAiAction(): Promise<void> {
        const current = actionProposal.value
        if (!current || !canConfirmAiAction.value || !options.executeConfirmedAiAction) {
            return
        }

        abortActionItemsRequest()
        actionProposalStatus.value = 'submitting'
        actionProposalError.value = null
        if ('_form' in actionInputErrors.value) {
            const nextErrors = { ...actionInputErrors.value }
            delete nextErrors['_form']
            actionInputErrors.value = nextErrors
        }

        const payload = buildAiActionExecutionPayload(current)
        await options.executeConfirmedAiAction({
            payload,
            isBulkEdit: current.is_bulk_edit,
            actionKey: current.action_key,
            contextRowKey:
                current.scope === 'row' ? (actionSelectedRowKey.value ?? undefined) : undefined,
            onSuccess: () => {
                dismissAiActionProposal()
            },
            onAiConflict: (err) => {
                actionDrift.value = extractActionDriftState(err)
                actionProposalStatus.value = 'ready'
            },
            onAiValidationError: (normalizedErrors, rawError) => {
                if (Object.keys(normalizedErrors).length > 0) {
                    actionInputErrors.value = normalizedErrors
                } else {
                    actionInputErrors.value = {
                        _form: [formatAiError(rawError, 'action')],
                    }
                }
                actionProposalStatus.value = 'ready'
            },
            onUnhandledError: (err) => {
                const msg = formatAiError(err, 'action')
                actionInputErrors.value = { _form: [msg] }
                actionProposalError.value = msg
                actionProposalStatus.value = 'ready'
            },
        })
    }

    async function dispatchRoutedCapabilityClient(
        capability: AiRoutedCapabilityToken,
        trimmedPrompt: string,
        mergeMode?: 'merge' | 'replace',
    ): Promise<void> {
        switch (capability) {
            case 'query':
                await submitAiQuery(
                    trimmedPrompt,
                    mergeMode !== undefined ? { mergeMode } : undefined,
                )
                break
            case 'conditional_formatting':
                await submitAiFormatting(
                    trimmedPrompt,
                    mergeMode !== undefined ? { mergeMode } : undefined,
                )
                break
            case 'action':
                await proposeAiAction(trimmedPrompt)
                break
            case 'batch_edits':
                await requestAiBatchEdits(trimmedPrompt)
                break
            case 'formula':
                await authorFormula(trimmedPrompt)
                break
            case 'saved_view':
                await submitAiSavedView(trimmedPrompt)
                break
            case 'quick_create':
                await submitAiQuickCreate(trimmedPrompt)
                break
            case 'summarize':
                await requestAiSummary(trimmedPrompt)
                break
            case 'investigate':
                await requestOutlierInvestigation(trimmedPrompt)
                break
            case 'approval_triage':
                await requestApprovalTriage(trimmedPrompt)
                break
            case 'diagnose':
                await diagnosePrompt(trimmedPrompt)
                break
            case 'what_if':
                await submitWhatIfSimulation(trimmedPrompt)
                break
        }
    }

    async function submitAiRoutedPrompt(
        rawPrompt: string,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiRoutedProposalResponse<TCells> | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_route
        if (trimmed === '' || !canRouteIntents.value || !endpoint) {
            return null
        }

        abortIntentRouteRequest()
        abortQueryRequest()
        abortPreviewRequest()
        abortFormattingRequest()
        const seq = intentRouteSeq
        const controller = new AbortController()
        intentRouteController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode
        lastSubmittedPrompt = trimmed

        intentRouteStatus.value = 'loading'
        intentRoute.value = null
        intentRouteError.value = null
        intentRoutePartialFailures.value = []
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        if (queryStatus.value === 'error') {
            queryStatus.value = hasAppliedUndoSnapshot() ? 'applied' : 'idle'
        }

        const rawState = toNonPaginatedQueryState(options.queryState.value)
        let requestState: Partial<TableQueryState> = rawState
        if (canViewNavigation.value) {
            const { now: _omittedNow, ...rest } = rawState
            requestState = rest
        }

        const wireHistory: AiConversationTurnWire[] | undefined =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? conversationHistory.value.slice(-maxTurns.value).map((turn) => ({
                      prompt: turn.prompt,
                      applied_explanation: turn.applied_explanation,
                      applied_patch: turn.applied_patch,
                  }))
                : undefined

        const selectedKeys = options.selectedRowKeys?.value ?? options.getSelection?.().keys ?? []
        const rawDiagCap = options.schema.value.ai?.diagnostics_max_row_keys
        const diagnosticsMaxRowKeys =
            typeof rawDiagCap === 'number' && Number.isFinite(rawDiagCap) && rawDiagCap > 0
                ? Math.floor(rawDiagCap)
                : 50
        const diagnosticRowKeys = selectedKeys.slice(0, diagnosticsMaxRowKeys)
        const diagnosticsPayload = canDiagnose.value
            ? {
                  prompt: trimmed,
                  state: requestState,
                  ...(diagnosticRowKeys.length > 0 ? { row_keys: diagnosticRowKeys } : {}),
              }
            : undefined

        const uiState = buildQueryUiState()
        const viewColumns =
            canSavedViews.value && options.getCurrentViewState
                ? options.getCurrentViewState().columns
                : undefined
        const mergedUiState: Record<string, unknown> | undefined =
            uiState !== undefined || viewColumns !== undefined
                ? {
                      ...(uiState ?? {}),
                      ...(viewColumns !== undefined
                          ? { columns: cloneSavedViewColumns(viewColumns) }
                          : {}),
                  }
                : undefined

        const currentViews: AiSavedViewClientViewSummary[] | undefined =
            canSavedViews.value && options.schema.value.preference_driver === 'client'
                ? (options.getViews?.() ?? [])
                      .filter((view) => !view.is_preset)
                      .slice(0, 50)
                      .map((view) => ({
                          id: view.id,
                          name: view.name,
                          group: view.group,
                      }))
                : undefined

        const activeViewId = options.getActiveViewId
            ? options.getActiveViewId()
            : (options.activeViewId?.value ?? options.queryState.value.view ?? null)
        const existingRules = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const body: AiIntentRoutePayload = {
            prompt: trimmed,
            state: requestState,
            existing_rules: existingRules,
            ...(requestOptions?.mergeMode !== undefined
                ? { merge_mode: requestOptions.mergeMode }
                : {}),
            ...(mergedUiState !== undefined ? { ui_state: mergedUiState } : {}),
            ...(selectedKeys.length > 0 ? { selected_row_keys: selectedKeys.slice(0, 500) } : {}),
            ...(diagnosticsPayload !== undefined ? { diagnostics: diagnosticsPayload } : {}),
            ...(activeViewId !== null && activeViewId !== ''
                ? { active_view_id: activeViewId }
                : {}),
            ...(currentViews !== undefined ? { current_views: currentViews } : {}),
            ...(wireHistory ? { history: wireHistory } : {}),
        }

        try {
            const response = await options.httpClient.request<AiRoutedProposalResponse<TCells>>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== intentRouteSeq || controller.signal.aborted) {
                return null
            }

            intentRouteController = null
            const data = response.data
            intentRoute.value = data.route
            intentRoutePartialFailures.value = data.partial_failures ?? []
            intentRouteStatus.value = 'ready'

            const proposals = data.proposals ?? {}
            const hasAnyProposal = Object.keys(proposals).length > 0
            if (data.dispatch === 'client' || !hasAnyProposal) {
                await dispatchRoutedCapabilityClient(
                    data.route.primary,
                    trimmed,
                    requestOptions?.mergeMode,
                )
                return data
            }

            if (proposals.query) {
                hydrateQueryProposal(proposals.query)
            } else if (queryStatus.value === 'proposal') {
                clearProposalUiState(hasAppliedUndoSnapshot() ? 'applied' : 'idle')
            }

            if (proposals.conditional_formatting) {
                formattingPrompt.value = rawPrompt
                hydrateFormattingProposal(proposals.conditional_formatting)
            }
            if (proposals.action) {
                lastProposedQueryState = rawState
                lastProposedSelection = null
                hydrateActionProposal(proposals.action)
            }
            if (proposals.batch_edits) {
                batchEditPrompt.value = rawPrompt
                batchEditResult.value = proposals.batch_edits
                batchEditError.value = null
                batchEditErrorDetail.value = null
                stageAiBatchEditDrafts(proposals.batch_edits)
                batchEditStatus.value = 'staged'
            }
            if (proposals.formula) {
                formulaProposal.value = proposals.formula
                formulaError.value = null
                formulaErrorDetail.value = null
                formulaStatus.value = 'ready'
            }
            if (proposals.saved_view) {
                savedViewPrompt.value = rawPrompt
                hydrateSavedViewProposal(proposals.saved_view)
            }
            if (proposals.quick_create) {
                quickCreateSnippet.value = rawPrompt
                hydrateQuickCreateProposal(proposals.quick_create)
            }
            if (proposals.summarize) {
                summaryQueryState.value = toNonPaginatedQueryState(options.queryState.value)
                summary.value = proposals.summarize
                summaryError.value = null
                summaryErrorDetail.value = null
                summaryBudgetExceeded.value = null
                summaryStatus.value = 'ready'
            }
            if (proposals.investigate) {
                outlierInvestigation.value = proposals.investigate
                outlierError.value = null
                outlierErrorDetail.value = null
                activeOutlierCardId.value = null
                outlierStatus.value = 'ready'
            }
            if (proposals.approval_triage) {
                triage.value = proposals.approval_triage
                triageError.value = null
                triageErrorDetail.value = null
                triageStatus.value = 'ready'
            }
            if (proposals.diagnose) {
                diagnosticResult.value = proposals.diagnose
                diagnosticError.value = null
                diagnosticErrorDetail.value = null
                diagnosticStatus.value = 'ready'
            }
            if (proposals.what_if) {
                whatIfPrompt.value = rawPrompt
                whatIfResult.value = proposals.what_if
                whatIfError.value = null
                whatIfErrorDetail.value = null
                whatIfStatus.value = 'ready'
            }

            return data
        } catch (err) {
            if (isAbortError(err) || seq !== intentRouteSeq || controller.signal.aborted) {
                return null
            }

            intentRouteController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            intentRouteStatus.value = 'error'
            intentRouteError.value = failure.primaryMessage
            queryBudgetExceeded.value = failure.budgetInfo
            queryError.value = failure.primaryMessage
            queryErrorDetail.value = failure.detail
            options.onError?.(errObj)
            return null
        }
    }

    onScopeDispose(() => {
        isDisposed = true
        briefSnapshotSeq++
        inflightSnapshotPromise = null
        inflightSnapshotStateKey = null
        cancelAiRequests()
    })

    return {
        canQuery,
        canColumnVisibility,
        canColumnLayout,
        canPinRows,
        canCompareRows,
        canRowDrillDown,
        canOpenAssistant,
        canChartComposer,
        canSummarize,
        canImportAssist,
        canProposeAction,
        canProposeBulkAction,
        canTriageApprovals,
        canDiagnose,
        canRouteIntents,
        canBatchEdit,
        canFormatRules,
        canAuthorFormula,
        assistantMode,
        setAssistantMode,
        canSavedViews,
        canQuickCreatePrefill,
        canExportPrefill,
        canSchedulePrefill,
        canAlertPrefill,
        canViewNavigation,
        canMultiTurn,
        maxTurns,
        canMultiLanguage,
        canCopyBrief,
        canAttachBriefSnapshot,
        canVoiceInput,
        canPromptLibrary,
        canSavePrompts,
        canSharePrompts,
        canUnitGrounding,
        canValueHints,
        canClarificationChips,
        canImpactPreview,
        canRecountFormattingImpact,
        queryImpactPreview,
        batchEditImpactPreview,
        actionImpactPreview,
        formattingImpactPreview,
        formattingImpactRecount: formattingImpactRecount as Readonly<Ref<AiProposalImpactPreview | null>>,
        impactPreviewStatus: impactPreviewStatus as Readonly<Ref<'idle' | 'loading' | 'ready' | 'error'>>,
        recountFormattingImpact,
        canCompoundProposals,
        canInvestigateOutliers,
        canWhatIfSimulation,
        linkedTargetTables,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse<TCells> | null>>,
        pendingClarifications,
        chosenClarificationOptionIds:
            chosenClarificationOptionIds as Readonly<Ref<ReadonlySet<string>>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        excludedPinRowKeys: excludedPinRowKeys as Readonly<Ref<ReadonlySet<string>>>,
        excludedCompareRowKeys: excludedCompareRowKeys as Readonly<Ref<ReadonlySet<string>>>,
        compareDifferencesOnly: compareDifferencesOnly as Readonly<Ref<boolean>>,
        lastAppliedCompare: lastAppliedCompare as Readonly<Ref<LastAppliedAiCompare<TCells> | null>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        previousUiSnapshot: previousUiSnapshot as Readonly<Ref<AiUiSnapshot | null>>,
        previousRowPinningSnapshot: previousRowPinningSnapshot as Readonly<
            Ref<RowPinningUndoSnapshot<TCells> | null>
        >,
        previousRowDrillDownSnapshot: previousRowDrillDownSnapshot as Readonly<
            Ref<RowDrillDownUndoSnapshot<TCells> | null>
        >,
        previousChartSnapshot: previousChartSnapshot as Readonly<Ref<AiChartSnapshot | null>>,
        stagedChartFilters: stagedChartFilters as Readonly<Ref<Record<string, FilterValue>>>,
        chartPreviewStatus: chartPreviewStatus as Readonly<Ref<'idle' | 'loading' | 'error'>>,
        chartPreviewError: chartPreviewError as Readonly<Ref<string | null>>,
        chartPreviewOverride: chartPreviewOverride as Readonly<Ref<AiChartResolveResponse | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        lastAppliedPinSummary: lastAppliedPinSummary as Readonly<
            Ref<{ action: 'pin' | 'unpin'; position: 'top' | 'bottom' | null; count: number } | null>
        >,
        lastAppliedDrillDownSummary: lastAppliedDrillDownSummary as Readonly<
            Ref<RowDrillDownAppliedSummary | null>
        >,
        conversationHistory:
            conversationHistory as Readonly<Ref<readonly AiConversationTurnEntry[]>>,
        turnCount,
        lastAppliedLocale: lastAppliedLocale as Readonly<Ref<string | null>>,
        lastAppliedDir: lastAppliedDir as Readonly<Ref<'ltr' | 'rtl' | null>>,
        lastAppliedProposalId: lastAppliedProposalId as Readonly<Ref<string | null>>,
        queryError: queryError as Readonly<Ref<string | null>>,
        queryErrorDetail: queryErrorDetail as Readonly<Ref<string | null>>,
        queryBudgetExceeded: queryBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        pendingExportPrefill: pendingExportPrefill as Readonly<Ref<AiExportPrefill | null>>,
        pendingSchedulePrefill: pendingSchedulePrefill as Readonly<Ref<AiSchedulePrefill | null>>,
        pendingAlertPrefill: pendingAlertPrefill as Readonly<Ref<AiAlertPrefill | null>>,
        summaryStatus: summaryStatus as Readonly<Ref<AiAsyncStatus>>,
        summary: summary as Readonly<Ref<AiSummaryResponse | null>>,
        summaryQueryState: summaryQueryState as Readonly<Ref<NonPaginatedTableQueryState | null>>,
        summaryError: summaryError as Readonly<Ref<string | null>>,
        summaryErrorDetail: summaryErrorDetail as Readonly<Ref<string | null>>,
        briefSnapshot: briefSnapshot as Readonly<Ref<AiBriefSnapshot | null>>,
        briefSnapshotStatus: briefSnapshotStatus as Readonly<
            Ref<'idle' | 'creating' | 'ready' | 'error'>
        >,
        briefSnapshotError: briefSnapshotError as Readonly<Ref<string | null>>,
        summaryBudgetExceeded: summaryBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        importAssistStatus: importAssistStatus as Readonly<Ref<AiAsyncStatus>>,
        importAssist: importAssist as Readonly<Ref<AiImportAssistResponse | null>>,
        importAssistError: importAssistError as Readonly<Ref<string | null>>,
        importAssistErrorDetail: importAssistErrorDetail as Readonly<Ref<string | null>>,
        importAssistBudgetExceeded:
            importAssistBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        triageStatus: triageStatus as Readonly<Ref<AiAsyncStatus>>,
        triage: triage as Readonly<Ref<AiApprovalTriageResponse | null>>,
        triageError: triageError as Readonly<Ref<string | null>>,
        triageErrorDetail: triageErrorDetail as Readonly<Ref<string | null>>,
        lastAppliedTriageChipId: lastAppliedTriageChipId as Readonly<Ref<string | null>>,
        triageHandoffNotice: triageHandoffNotice as Readonly<Ref<string | null>>,
        diagnosticStatus: diagnosticStatus as Readonly<Ref<AiAsyncStatus>>,
        diagnosticResult: diagnosticResult as Readonly<Ref<AiDiagnosticResponse | null>>,
        diagnosticError: diagnosticError as Readonly<Ref<string | null>>,
        diagnosticErrorDetail: diagnosticErrorDetail as Readonly<Ref<string | null>>,
        promptLibraryStatus: promptLibraryStatus as Readonly<Ref<AiAsyncStatus>>,
        promptTemplates: promptTemplates as Readonly<Ref<readonly AiPromptTemplateSchema[]>>,
        promptLibraryError: promptLibraryError as Readonly<Ref<string | null>>,
        promptOwnedCount: promptOwnedCount as Readonly<Ref<number>>,
        activePromptTemplateId: activePromptTemplateId as Readonly<Ref<string | null>>,
        intentRoute: intentRoute as Readonly<Ref<AiIntentRouteWire | null>>,
        intentRouteStatus: intentRouteStatus as Readonly<Ref<AiAsyncStatus>>,
        intentRouteError: intentRouteError as Readonly<Ref<string | null>>,
        intentRoutePartialFailures:
            intentRoutePartialFailures as Readonly<Ref<readonly AiRoutedPartialFailure[]>>,
        actionProposalStatus: actionProposalStatus as Readonly<Ref<AiActionProposalStatus>>,
        actionProposal: actionProposal as Readonly<Ref<AiActionProposalResponse | null>>,
        actionProposalError: actionProposalError as Readonly<Ref<string | null>>,
        actionInputValues,
        actionCheckedFields,
        actionInputErrors: actionInputErrors as Readonly<Ref<Record<string, string[]>>>,
        actionDeselectedKeys: actionDeselectedKeys as Readonly<Ref<ReadonlySet<string>>>,
        actionSelectedRowKey,
        actionItemsSearch: actionItemsSearch as Readonly<Ref<string>>,
        actionItemsPerPage: actionItemsPerPage as Readonly<Ref<number>>,
        actionDrift: actionDrift as Readonly<Ref<AiActionDriftState | null>>,
        actionDangerAcknowledged,
        actionDangerPhraseInput,
        actionSelectedCount,
        canConfirmAiAction,
        batchEditStatus: batchEditStatus as Readonly<Ref<AiBatchEditStatus>>,
        batchEditPrompt: batchEditPrompt as Readonly<Ref<string>>,
        batchEditResult: batchEditResult as Readonly<Ref<AiBatchEditStagingResponse | null>>,
        batchEditError: batchEditError as Readonly<Ref<string | null>>,
        batchEditErrorDetail: batchEditErrorDetail as Readonly<Ref<string | null>>,
        batchEditPreservedManualCount: batchEditPreservedManualCount as Readonly<Ref<number>>,
        formattingStatus: formattingStatus as Readonly<Ref<AiFormattingStatus>>,
        formattingPrompt: formattingPrompt as Readonly<Ref<string>>,
        formattingProposal: formattingProposal as Readonly<Ref<AiFormattingProposalResponse | null>>,
        excludedFormattingRuleIds:
            excludedFormattingRuleIds as Readonly<Ref<ReadonlySet<string>>>,
        formattingPreviewRules,
        previousFormattingRulesSnapshot:
            previousFormattingRulesSnapshot as Readonly<
                Ref<readonly ConditionalFormattingRule[] | null>
            >,
        lastSavedFormattingProposalId:
            lastSavedFormattingProposalId as Readonly<Ref<string | null>>,
        lastFormattingExplanation: lastFormattingExplanation as Readonly<Ref<string | null>>,
        formattingError: formattingError as Readonly<Ref<string | null>>,
        formattingErrorDetail: formattingErrorDetail as Readonly<Ref<string | null>>,
        formulaStatus: formulaStatus as Readonly<Ref<AiAsyncStatus>>,
        formulaProposal: formulaProposal as Readonly<Ref<AiFormulaProposalResponse | null>>,
        formulaError: formulaError as Readonly<Ref<string | null>>,
        formulaErrorDetail: formulaErrorDetail as Readonly<Ref<string | null>>,
        savedViewStatus: savedViewStatus as Readonly<Ref<AiSavedViewStatus>>,
        savedViewPrompt: savedViewPrompt as Readonly<Ref<string>>,
        savedViewProposal: savedViewProposal as Readonly<Ref<AiSavedViewProposalResponse | null>>,
        savedViewDraft: savedViewDraft as Readonly<Ref<AiSavedViewDraft | null>>,
        excludedSavedViewChipKeys: excludedSavedViewChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        savedViewError: savedViewError as Readonly<Ref<string | null>>,
        savedViewErrorDetail: savedViewErrorDetail as Readonly<Ref<string | null>>,
        lastSavedView: lastSavedView as Readonly<Ref<SavedViewSchema | null>>,
        quickCreateStatus: quickCreateStatus as Readonly<Ref<AiAsyncStatus>>,
        quickCreateSnippet: quickCreateSnippet as Readonly<Ref<string>>,
        quickCreateProposal: quickCreateProposal as Readonly<Ref<AiQuickCreateProposalResponse | null>>,
        quickCreateFilledFields: quickCreateFilledFields as Readonly<
            Ref<Readonly<Record<string, AiQuickCreateFieldMeta>>>
        >,
        quickCreateMissingFields,
        quickCreateError: quickCreateError as Readonly<Ref<string | null>>,
        quickCreateErrorDetail: quickCreateErrorDetail as Readonly<Ref<string | null>>,
        canUndoQuickCreatePrefill,
        outlierStatus: outlierStatus as Readonly<Ref<AiAsyncStatus>>,
        outlierInvestigation: outlierInvestigation as Readonly<Ref<AiOutlierInvestigationResponse | null>>,
        outlierError: outlierError as Readonly<Ref<string | null>>,
        outlierErrorDetail: outlierErrorDetail as Readonly<Ref<string | null>>,
        activeOutlierCardId: activeOutlierCardId as Readonly<Ref<string | null>>,
        whatIfStatus: whatIfStatus as Readonly<Ref<AiAsyncStatus>>,
        whatIfPrompt: whatIfPrompt as Readonly<Ref<string>>,
        whatIfResult: whatIfResult as Readonly<Ref<AiWhatIfSimulationResponse | null>>,
        whatIfError: whatIfError as Readonly<Ref<string | null>>,
        whatIfErrorDetail: whatIfErrorDetail as Readonly<Ref<string | null>>,
        compoundProposal: compoundProposal as Readonly<Ref<AiCompoundProposalResponse<TCells> | null>>,
        compoundStatus: compoundStatus as Readonly<Ref<AiCompoundStatus>>,
        compoundError: compoundError as Readonly<Ref<string | null>>,
        compoundSectionIncluded: compoundSectionIncluded as Readonly<
            Ref<Record<AiCompoundSectionKey, boolean>>
        >,
        lastAppliedCompound: lastAppliedCompound as Readonly<Ref<LastAppliedAiCompound | null>>,
        canUndoLastAiQuery,
        setPrompt,
        submitAiQuery,
        resolveClarification,
        submitAiRoutedPrompt,
        toggleProposalChip,
        toggleProposalPinRow,
        setAllProposalPinRows,
        toggleProposalCompareRow,
        setCompareDifferencesOnly,
        reopenLastAiComparison,
        applyAiProposal,
        applyAiProposalAndStagePrefill,
        clearPendingPrefill,
        discardAiProposal,
        undoLastAiQuery,
        stepBackToTurn,
        resetConversation,
        updateProposedChartSpec,
        resolveChartForState,
        requestAiSummary,
        clearAiSummary,
        ensureBriefSnapshot,
        clearBriefSnapshot,
        recordBriefCopy,
        requestAiImportAssist,
        applyAiImportSuggestions,
        proposeAiAction,
        fetchAiActionItemsPage,
        refreshAiActionProposal,
        toggleAiActionRow,
        toggleAiActionPageSelection,
        resetAiActionDeselections,
        selectAiActionSingleRow,
        validateAiActionField,
        confirmAiAction,
        dismissAiActionProposal,
        setBatchEditPrompt,
        requestAiBatchEdits,
        applyBatchEditTargetFilter,
        clearAiBatchEdit,
        setFormattingPrompt,
        submitAiFormatting,
        toggleProposedFormattingRule,
        saveAiFormattingProposal,
        discardAiFormattingProposal,
        undoLastAiFormatting,
        resetFormattingState,
        authorFormula,
        clearFormulaProposal,
        saveFormulaProposal,
        setSavedViewPrompt,
        submitAiSavedView,
        updateSavedViewDraft,
        toggleSavedViewProposalChip,
        confirmAiSavedView,
        discardAiSavedViewProposal,
        setQuickCreateSnippet,
        submitAiQuickCreate,
        clearQuickCreateFieldHighlight,
        undoQuickCreatePrefill,
        dismissQuickCreatePrefill,
        requestOutlierInvestigation,
        applyOutlierCard,
        clearOutlierInvestigation,
        setWhatIfPrompt,
        submitWhatIfSimulation,
        recalculateWhatIfSimulation,
        applyWhatIfScopeToView,
        clearWhatIfSimulation,
        requestApprovalTriage,
        applyApprovalTriageChip,
        handoffApprovalTriageToBulkReview,
        clearApprovalTriage,
        diagnoseMissingRecord,
        diagnoseActionEligibility,
        diagnosePrompt,
        applyDiagnosticRemediation,
        clearDiagnostics,
        loadPromptLibrary,
        selectPromptTemplate,
        runPromptTemplate,
        savePromptTemplate,
        updatePromptTemplate,
        deletePromptTemplate,
        sendAiFeedback,
        submitAiCompound,
        toggleCompoundSection,
        applyAiCompoundProposal,
        discardAiCompoundProposal,
        saveCompoundFormattingSection,
        stageCompoundSavedViewSection,
        promoteTransientFormattingRules,
        cancelAiRequests,
    }
}

export {
    buildEffectiveSavedViewState,
    buildProposalChipKey,
    cloneSavedViewState,
    countExtractedQuickCreateFields,
    extractNonDefaultQuickCreateValues,
    getIncludedCompareRows,
    hasActiveProposalQueryChanges,
    hasNonEmptyQueryPatch,
}

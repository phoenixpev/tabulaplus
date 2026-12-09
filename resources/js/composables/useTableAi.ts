import { computed, onScopeDispose, ref, shallowRef, watch, type Ref } from 'vue'
import type {
    ColumnOrderState,
    ColumnPinningState,
    ColumnVisibilityState,
} from '@tanstack/vue-table'
import { translate } from '../formatters'
import { TableHttpError, generateIdempotencyKey } from '../transports/types'
import { buildInitialFieldValues, isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
import {
    VALID_DENSITIES,
    VALID_WRAP_MODES,
    buildSchemaDefaultColumnState,
    isSafePreferenceKey,
    mergeColumnOrder,
    sanitizeWrapModes,
} from '../utils/columnPreferences'
import { isPlainRecord } from '../utils/guards'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import { buildActionFieldInput, normalizeActionFieldErrors } from './useTableActions'
import type {
    AiActionDriftState,
    AiActionProposalStatus,
    AiAssistantMode,
    AiAsyncStatus,
    AiBatchEditStatus,
    AiFormattingStatus,
    AiQueryStatus,
    AiUiSnapshot,
    CompareModalOpenOptions,
    LastAppliedAiCompare,
    RowPinningUndoSnapshot,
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
import type { FilterValue, NonPaginatedTableQueryState, TableQueryState } from '../types/state'
import type {
    ActionExecutionPayload,
    AiActionItemsRequestPayload,
    AiActionItemsResponse,
    AiActionProposalResponse,
    AiActionProposeRequestPayload,
    AiBatchEditRequestPayload,
    AiBatchEditStagingResponse,
    AiCompareRowsPreviewRow,
    AiFormattingProposalResponse,
    AiFormattingRequestPayload,
    AiFormulaExistingDraft,
    AiFormulaProposalResponse,
    AiFormulaRequestPayload,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiPinnedRowsInput,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiQueryUiStatePayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiUiPatch,
    ConditionalFormattingRule,
    FormulaSaveSetPayload,
    SaveFormulaProposalInput,
    TableRow,
} from '../types/wire'

const MAX_CLIENT_PINNED_ROWS_PER_BAND = 50

const GENERIC_HTTP_STATUS_MESSAGES = new Set([
    'bad gateway',
    'service unavailable',
    'too many requests',
    'gateway timeout',
    'internal server error',
    'unprocessable content',
    'unprocessable entity',
])

function isNonHtmlErrorMessage(value: unknown): value is string {
    if (typeof value !== 'string') {
        return false
    }
    const trimmed = value.trim()
    return trimmed !== '' && !trimmed.startsWith('<') && !/^HTTP \d{3}$/i.test(trimmed)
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
        const trimmed = err.message.trim()
        if (!GENERIC_HTTP_STATUS_MESSAGES.has(trimmed.toLowerCase())) {
            return trimmed
        }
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

function isAbortError(err: unknown): boolean {
    if (err instanceof DOMException && err.name === 'AbortError') {
        return true
    }
    return err instanceof Error && err.name === 'AbortError'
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
function hasPatchQueryFields(patch: AiQueryPatch, excluded: ReadonlySet<string>): boolean {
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
    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        return true
    }
    if (patch.per_page !== undefined) {
        return true
    }
    if (
        (patch.date_start !== undefined ||
            patch.date_end !== undefined ||
            patch.date_period !== undefined) &&
        !excluded.has('date_window:date_window')
    ) {
        return true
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
        caps.wrap_toggle !== false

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

    if (
        !activeResetLayout &&
        !hasVisibilityOp &&
        !hasOrderingOp &&
        !hasPinningOp &&
        !hasDensityOp &&
        !hasWrapOp &&
        !hasColumnWrapOp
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

    let mutatedVisibility = false
    let mutatedOrder = activeResetLayout && caps.column_ordering
    let mutatedPinning = activeResetLayout && caps.column_pinning
    let mutatedDensity = activeResetLayout && caps.density_toggle
    let mutatedWrapMode = activeResetLayout && caps.wrap_toggle !== false
    let mutatedColumnWrapModes = activeResetLayout && caps.wrap_toggle !== false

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

    return Object.keys(result).length > 0 ? result : null
}

function hasActiveProposalQueryChanges<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    currentProposal: AiQueryProposalResponse<TCells> | null,
    excludedChips: ReadonlySet<string>,
): boolean {
    if (!currentProposal) {
        return false
    }
    return hasPatchQueryFields(currentProposal.patch, excludedChips)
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

function buildAppliedPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    defaultSort: TableQueryState['sort'],
    defaultTab: string | null,
): Partial<TableQueryState> {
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
        const nextFilters: Record<string, FilterValue> =
            mergeMode === 'replace' ? {} : { ...snapshot.filters }

        for (const [key, value] of Object.entries(patch.filters)) {
            if (excluded.has(`filter:${key}`)) {
                if (mergeMode === 'replace' && key in snapshot.filters) {
                    const prior = snapshot.filters[key]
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
        nextPatch.filters = cleanFilterMap(nextFilters)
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

    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        nextPatch.mode = patch.mode
    }

    if (patch.per_page !== undefined) {
        nextPatch.per_page = patch.per_page
    }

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

    return nextPatch
}

export function useTableAi<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseTableAiOptions<TCells>): UseTableAiReturn<TCells> {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse<TCells> | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const excludedPinRowKeys = shallowRef<ReadonlySet<string>>(new Set())
    const excludedCompareRowKeys = shallowRef<ReadonlySet<string>>(new Set())
    const compareDifferencesOnly = shallowRef(false)
    const lastAppliedCompare = shallowRef<LastAppliedAiCompare<TCells> | null>(null)
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const previousUiSnapshot = shallowRef<AiUiSnapshot | null>(null)
    const previousRowPinningSnapshot = shallowRef<RowPinningUndoSnapshot<TCells> | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const lastAppliedPinSummary = shallowRef<{
        action: 'pin' | 'unpin'
        position: 'top' | 'bottom' | null
        count: number
    } | null>(null)
    const queryError = shallowRef<string | null>(null)
    const queryErrorDetail = shallowRef<string | null>(null)

    const summaryStatus = shallowRef<AiAsyncStatus>('idle')
    const summary = shallowRef<AiSummaryResponse | null>(null)
    const summaryError = shallowRef<string | null>(null)
    const summaryErrorDetail = shallowRef<string | null>(null)

    const importAssistStatus = shallowRef<AiAsyncStatus>('idle')
    const importAssist = shallowRef<AiImportAssistResponse | null>(null)
    const importAssistError = shallowRef<string | null>(null)
    const importAssistErrorDetail = shallowRef<string | null>(null)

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
    const lastFormattingExplanation = shallowRef<string | null>(null)
    const formattingError = shallowRef<string | null>(null)
    const formattingErrorDetail = shallowRef<string | null>(null)

    const formulaStatus = shallowRef<AiAsyncStatus>('idle')
    const formulaProposal = shallowRef<AiFormulaProposalResponse | null>(null)
    const formulaError = shallowRef<string | null>(null)
    const formulaErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let lastFormattingMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let actionProposeController: AbortController | null = null
    let actionItemsController: AbortController | null = null
    let batchEditController: AbortController | null = null
    let formattingController: AbortController | null = null
    let formulaController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let actionProposeSeq = 0
    let actionItemsSeq = 0
    let batchEditSeq = 0
    let formattingSeq = 0
    let formattingEpoch = 0
    let formulaSeq = 0
    let lastProposedQueryState: NonPaginatedTableQueryState | null = null
    let lastProposedSelection: {
        keys: readonly string[]
        excluded_keys: readonly string[]
        select_all_matching: boolean
        cohort?: Record<string, unknown> | null | undefined
    } | null = null
    let prevInputValuesSnapshot: Record<string, unknown> = {}
    let isSyncingActionInputs = false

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
            caps.wrap_toggle !== false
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

    const canOpenAssistant = computed<boolean>(
        () => canQuery.value || canPinRows.value || canCompareRows.value,
    )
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

    function isModeEnabled(mode: AiAssistantMode): boolean {
        if (mode === 'query') return canOpenAssistant.value
        if (mode === 'action') return canProposeAction.value
        if (mode === 'batch_edits') return canBatchEdit.value
        return canAuthorFormula.value
    }

    function resolveFallbackMode(): AiAssistantMode {
        if (canOpenAssistant.value) return 'query'
        if (canProposeAction.value) return 'action'
        if (canBatchEdit.value) return 'batch_edits'
        if (canAuthorFormula.value) return 'formula'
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
        [canOpenAssistant, canProposeAction, canBatchEdit, canAuthorFormula],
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

    function formatAiError(
        err: unknown,
        contextOrEmptyKey: AiAssistantMode | string = 'query',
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
            return translate(s, t, 'errors.generic')
        }

        if (err instanceof Error && err.message.trim() !== '') {
            return err.message
        }

        return translate(s, t, 'errors.generic')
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

    function abortFormulaRequest(): void {
        formulaSeq++
        if (formulaController !== null) {
            formulaController.abort()
            formulaController = null
        }
    }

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
    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canOpenAssistant.value || !endpoint) {
            return null
        }

        abortQueryRequest()
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false

        let pinnedRowsPayload: AiPinnedRowsInput | undefined
        if (canPinRows.value && options.getRowPinning) {
            const currentPins = options.getRowPinning()
            const top = currentPins.top.slice(0, MAX_CLIENT_PINNED_ROWS_PER_BAND)
            const bottom = currentPins.bottom.slice(0, MAX_CLIENT_PINNED_ROWS_PER_BAND)
            if (top.length > 0 || bottom.length > 0) {
                pinnedRowsPayload = { top, bottom }
            }
        }

        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(pinnedRowsPayload !== undefined ? { pinned_rows: pinnedRowsPayload } : {}),
        }

        if ((canColumnVisibility.value || canColumnLayout.value) && options.getUiSnapshot) {
            const currentUi = options.getUiSnapshot()
            const s = options.schema.value
            const caps = s.capabilities
            const safeColumns = s.columns.filter((c) => isSafePreferenceKey(c.key))
            const colByKey = new Map(safeColumns.map((c) => [c.key, c]))
            const allowedKeys = new Set(colByKey.keys())
            const uiState: AiQueryUiStatePayload = {}

            if (canColumnVisibility.value) {
                const visibility: Record<string, boolean> = {}
                for (const col of safeColumns) {
                    const val = currentUi.columnVisibility?.[col.key]
                    visibility[col.key] = val !== undefined ? Boolean(val) : !col.hidden_by_default
                }
                uiState.column_visibility = visibility
            }

            if (canColumnLayout.value) {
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
            }

            if (Object.keys(uiState).length > 0) {
                body.ui_state = uiState
            }
        }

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
            proposal.value = response.data
            excludedChipKeys.value = new Set()
            excludedPinRowKeys.value = new Set()
            excludedCompareRowKeys.value = new Set()
            compareDifferencesOnly.value = Boolean(
                response.data.compare_rows?.rule.highlight_differences_only ?? false,
            )
            queryError.value = null
            queryErrorDetail.value = null
            queryStatus.value = 'proposal'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            proposal.value = null
            excludedPinRowKeys.value = new Set()
            excludedCompareRowKeys.value = new Set()
            compareDifferencesOnly.value = false
            queryError.value = primaryMessage
            queryErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            queryStatus.value = 'error'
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

    function applyAiProposal(): void {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        const hasEffectiveQueryPatch =
            canQuery.value &&
            hasPatchQueryFields(currentProposal.patch, excludedChipKeys.value)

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
                      excludedChipKeys.value,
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
            compareProposal === null

        const shouldBuildQueryPatch = hasEffectiveQueryPatch || isPureReplaceReset

        const appliedPatch = shouldBuildQueryPatch
            ? buildAppliedPatch(
                  currentProposal.patch,
                  snapshot,
                  excludedChipKeys.value,
                  mergeMode,
                  options.schema.value.default_sort,
                  defaultTab,
              )
            : null

        const hasQueryChanges =
            appliedPatch !== null &&
            (Object.keys(appliedPatch).some((k) => k !== 'page' && k !== 'cursor') ||
                isPureReplaceReset)

        if (!hasQueryChanges && nextUiSnapshot === null && includedPinRows.length === 0 && !hasReadyCompare) {
            return
        }

        const pinSnapshot =
            includedPinRows.length > 0 && options.captureRowPinningSnapshot
                ? options.captureRowPinningSnapshot()
                : null

        previousStateSnapshot.value = hasQueryChanges ? snapshot : null
        previousUiSnapshot.value =
            nextUiSnapshot !== null && currentUiSnapshot !== null
                ? capturePreviousUiSnapshot(currentUiSnapshot, nextUiSnapshot)
                : null
        previousRowPinningSnapshot.value = pinSnapshot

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

        lastAppliedExplanation.value = currentProposal.explanation
        lastAppliedPinSummary.value =
            pinPayload !== null && includedPinRows.length > 0
                ? {
                      action: pinPayload.action,
                      position: pinPayload.position,
                      count: includedPinRows.length,
                  }
                : null

        proposal.value = null
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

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
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value =
            previousStateSnapshot.value !== null ||
            previousUiSnapshot.value !== null ||
            previousRowPinningSnapshot.value !== null ||
            lastAppliedCompare.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        const uiSnapshot = previousUiSnapshot.value
        const pinSnapshot = previousRowPinningSnapshot.value
        if (snapshot === null && uiSnapshot === null && pinSnapshot === null) {
            return
        }

        let restored: TableQueryState | null = null
        if (snapshot !== null) {
            const currentState = options.queryState.value
            restored = cloneQueryState(snapshot)
            if (currentState.date_start !== undefined && snapshot.date_start === undefined) {
                restored.date_start = undefined
            }
            if (currentState.date_end !== undefined && snapshot.date_end === undefined) {
                restored.date_end = undefined
            }
            if (currentState.date_period !== undefined && snapshot.date_period === undefined) {
                restored.date_period = undefined
            }
        }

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
        }

        previousStateSnapshot.value = null
        previousUiSnapshot.value = null
        previousRowPinningSnapshot.value = null
        lastAppliedExplanation.value = null
        lastAppliedPinSummary.value = null
        lastAppliedCompare.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        excludedPinRowKeys.value = new Set()
        excludedCompareRowKeys.value = new Set()
        compareDifferencesOnly.value = false
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'idle'

        if (restoredUi !== null && options.applyUiSnapshot) {
            options.applyUiSnapshot(restoredUi)
        }
        if (pinSnapshot !== null) {
            options.restoreRowPinningSnapshot?.(pinSnapshot)
        }
        if (restored !== null) {
            options.applyQueryState(restored)
        }
    }

    async function requestAiSummary(
        focusPrompt?: string,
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

        const trimmedFocus = focusPrompt?.trim()
        const body: AiSummaryRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmedFocus ? { prompt: trimmedFocus } : {}),
        }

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
            summary.value = response.data
            summaryError.value = null
            summaryErrorDetail.value = null
            summaryStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            summaryError.value = primaryMessage
            summaryErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            summaryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearAiSummary(): void {
        abortSummaryRequest()
        summary.value = null
        summaryError.value = null
        summaryErrorDetail.value = null
        summaryStatus.value = 'idle'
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
            importAssistStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            importAssistError.value = primaryMessage
            importAssistErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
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

        const defaultTab = options.schema.value.tabs[0]?.key ?? null
        const nextPatch = buildAppliedPatch(
            patch,
            cloneQueryState(options.queryState.value),
            new Set(),
            'replace',
            options.schema.value.default_sort,
            defaultTab,
        )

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

    function clearFormattingDraftState(keepUndoSnapshot = false): void {
        formattingProposal.value = null
        excludedFormattingRuleIds.value = new Set()
        formattingError.value = null
        formattingErrorDetail.value = null
        if (!keepUndoSnapshot) {
            previousFormattingRulesSnapshot.value = null
            lastFormattingExplanation.value = null
        }
        options.setDraftFormattingRules?.(null)
    }

    function resetFormattingState(): void {
        formattingEpoch++
        abortFormattingRequest()
        lastFormattingMergeMode = null
        clearFormattingDraftState(false)
        formattingStatus.value = 'idle'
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
            if (!canFormatRules.value) {
                clearFormattingDraftState()
                formattingStatus.value = 'idle'
                return null
            }

            formattingProposal.value = response.data
            excludedFormattingRuleIds.value = new Set()
            formattingError.value = null
            formattingErrorDetail.value = null
            formattingStatus.value = 'preview'
            options.setDraftFormattingRules?.(formattingPreviewRules.value)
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
        if (formattingProposal.value !== null) {
            options.setDraftFormattingRules?.(formattingPreviewRules.value)
        }
    }

    async function saveAiFormattingProposal(): Promise<boolean> {
        const currentProposal = formattingProposal.value
        if (!currentProposal || !options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        const committedSnapshot = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const rulesToSave = cloneFormattingRules(formattingPreviewRules.value)
        const priorUndoSnapshot = previousFormattingRulesSnapshot.value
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
            lastFormattingExplanation.value = currentProposal.explanation
            formattingProposal.value = null
            excludedFormattingRuleIds.value = new Set()
            options.setDraftFormattingRules?.(null)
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
            formattingStatus.value = 'preview'
            options.onError?.(errObj)
            return false
        }
    }

    function discardAiFormattingProposal(): void {
        abortFormattingRequest()
        clearFormattingDraftState(true)
        formattingStatus.value =
            previousFormattingRulesSnapshot.value !== null ? 'saved' : 'idle'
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

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortActionProposeRequest()
        abortActionItemsRequest()
        abortBatchEditRequest()
        abortFormattingRequest()
        abortFormulaRequest()

        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null ||
                        previousUiSnapshot.value !== null ||
                        previousRowPinningSnapshot.value !== null ||
                        lastAppliedCompare.value !== null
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
        if (formulaStatus.value === 'loading') {
            formulaStatus.value = formulaProposal.value !== null ? 'ready' : 'idle'
        }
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

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canColumnVisibility,
        canColumnLayout,
        canPinRows,
        canCompareRows,
        canOpenAssistant,
        canSummarize,
        canImportAssist,
        canProposeAction,
        canProposeBulkAction,
        canBatchEdit,
        canFormatRules,
        canAuthorFormula,
        assistantMode,
        setAssistantMode,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse<TCells> | null>>,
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
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        lastAppliedPinSummary: lastAppliedPinSummary as Readonly<
            Ref<{ action: 'pin' | 'unpin'; position: 'top' | 'bottom' | null; count: number } | null>
        >,
        queryError: queryError as Readonly<Ref<string | null>>,
        queryErrorDetail: queryErrorDetail as Readonly<Ref<string | null>>,
        summaryStatus: summaryStatus as Readonly<Ref<AiAsyncStatus>>,
        summary: summary as Readonly<Ref<AiSummaryResponse | null>>,
        summaryError: summaryError as Readonly<Ref<string | null>>,
        summaryErrorDetail: summaryErrorDetail as Readonly<Ref<string | null>>,
        importAssistStatus: importAssistStatus as Readonly<Ref<AiAsyncStatus>>,
        importAssist: importAssist as Readonly<Ref<AiImportAssistResponse | null>>,
        importAssistError: importAssistError as Readonly<Ref<string | null>>,
        importAssistErrorDetail: importAssistErrorDetail as Readonly<Ref<string | null>>,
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
        lastFormattingExplanation: lastFormattingExplanation as Readonly<Ref<string | null>>,
        formattingError: formattingError as Readonly<Ref<string | null>>,
        formattingErrorDetail: formattingErrorDetail as Readonly<Ref<string | null>>,
        formulaStatus: formulaStatus as Readonly<Ref<AiAsyncStatus>>,
        formulaProposal: formulaProposal as Readonly<Ref<AiFormulaProposalResponse | null>>,
        formulaError: formulaError as Readonly<Ref<string | null>>,
        formulaErrorDetail: formulaErrorDetail as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        toggleProposalPinRow,
        setAllProposalPinRows,
        toggleProposalCompareRow,
        setCompareDifferencesOnly,
        reopenLastAiComparison,
        applyAiProposal,
        discardAiProposal,
        undoLastAiQuery,
        requestAiSummary,
        clearAiSummary,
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
        cancelAiRequests,
    }
}

export { buildProposalChipKey, getIncludedCompareRows, hasActiveProposalQueryChanges }

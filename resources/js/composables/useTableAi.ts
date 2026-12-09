import { computed, onScopeDispose, shallowRef, type Ref } from 'vue'
import type {
    ColumnOrderState,
    ColumnPinningState,
    ColumnVisibilityState,
} from '@tanstack/vue-table'
import { translate } from '../formatters'
import { TableHttpError } from '../transports/types'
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
import type {
    AiAsyncStatus,
    AiQueryStatus,
    AiUiSnapshot,
    CompareModalOpenOptions,
    LastAppliedAiCompare,
    RowPinningUndoSnapshot,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { ColumnSchema, TableDensity, TableSchema, WrapMode } from '../types/schema'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiCompareRowsPreviewRow,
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

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0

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

    function formatAiError(err: unknown): string {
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
            if (err.code === 'ai_proposal_empty') {
                return translate(s, t, 'ai.proposal_empty')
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

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()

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
        cancelAiRequests,
    }
}

export { buildProposalChipKey, getIncludedCompareRows, hasActiveProposalQueryChanges }

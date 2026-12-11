import { router } from '@inertiajs/vue3'
import { computed, onScopeDispose, ref, shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import type { RowSelectionState } from '@tanstack/vue-table'
import { resolveHttpErrorMessage, translate } from '../formatters'
import {
    buildActionModalUrl,
    generateIdempotencyKey,
    TableHttpError,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import {
    buildInitialFieldValues,
    buildQuickCreateFieldValues,
    cohortsMatch,
    flattenActions,
    isActionFieldVisible,
    isBulkEditAction,
    stripErrorKeyPrefix,
} from '../utils/actionFields'
import { resolveRowActionDisabledReason } from '../components/rowHelpers'
import { extractPartialFailures } from '../utils/approvals'
import { copyTextToClipboard } from '../utils/clipboard'
import { isAbortError } from '../utils/http'
import { toNonPaginatedQueryState } from '../utils/queryState'
import { isSameOriginSafeUrl, sanitizeSafeUrl } from '../utils/url'
import { useStatusPoller } from './useStatusPoller'
import { useTableMerge } from './useTableMerge'
import type {
    ActionDryRunState,
    ActionToastItem,
    ActionToastTone,
    CompareModalOpenOptions,
    FrontendActionEvent,
    ManagedModalState,
    MergeModalState,
    PendingActionDialogState,
    TabulaTranslator,
    UndoToastItem,
    UseTableMergeReturn,
} from '../types/components'
import type {
    ActionSchema,
    ModalActionSchema,
    TableSchema,
} from '../types/schema'
import type { FilterValue, TableQueryState } from '../types/state'
import type { TableHttpClient, TableTransport, TransportConnection } from '../types/transport'
import type {
    ActionDownloadResponse,
    ActionExecutionPayload,
    ActionExecutionResponse,
    ActionPartialFailureMeta,
    ActionResult,
    AiDiagnosticSelectionPatch,
    BulkActionBatchStatus,
    BulkActionDryRunPayload,
    BulkActionDryRunResponse,
    BulkActionQueuedResponse,
    CreateRowResponse,
    PaginationMeta,
    SelectionDriftConflict,
    SelectionSummaryResponse,
    TableEndpoints,
    TableRow,
    TableSummaries,
    TableSummaryItem,
    UndoTokenPayload,
} from '../types/wire'

export interface NumericColumnStats {
    numericCount: number
    sum: number
    avg: number | null
    min: number | null
    max: number | null
}

/**
 * Computes numeric selection summary metrics (count, sum, avg, min, max) in a single O(N) pass
 * without intermediate array allocation or Math.min/max argument spreading.
 */
export function computeNumericColumnStats<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(rows: readonly TableRow<TCells>[], colKey: string): NumericColumnStats {
    let numericCount = 0
    let sum = 0
    let min = Number.POSITIVE_INFINITY
    let max = Number.NEGATIVE_INFINITY

    for (const row of rows) {
        const raw = row.cells[colKey]
        let num: number
        if (typeof raw === 'number') {
            if (!Number.isFinite(raw)) {
                continue
            }
            num = raw
        } else if (typeof raw === 'string') {
            if (raw.trim() === '') {
                continue
            }
            num = Number(raw)
            if (!Number.isFinite(num)) {
                continue
            }
        } else {
            continue
        }

        numericCount++
        sum += num
        if (num < min) {
            min = num
        }
        if (num > max) {
            max = num
        }
    }

    if (numericCount === 0) {
        return { numericCount: 0, sum: 0, avg: null, min: null, max: null }
    }

    return {
        numericCount,
        sum,
        avg: sum / numericCount,
        min,
        max,
    }
}

export interface UseTableActionsOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    meta: ComputedRef<PaginationMeta>
    payloadSummaries: ComputedRef<TableSummaries>
    queryState: Readonly<Ref<TableQueryState>>
    rowSelection: Ref<RowSelectionState>
    transport: TableTransport<TableRow<TCells>>
    connection: TransportConnection<TableRow<TCells>>
    httpClient: TableHttpClient
    precognitionEnabled: ComputedRef<boolean>
    pluginTranslator?: TabulaTranslator | undefined
    frontendActions?:
        | Record<string, (event: FrontendActionEvent<TCells>) => void | Promise<void>>
        | undefined
    onFrontendAction?: ((event: FrontendActionEvent<TCells>) => void | Promise<void>) | undefined
    onActionResult?: ((result: ActionResult) => void) | undefined
    onRefreshDetail?: ((rowKey: string) => Promise<void>) | undefined
    onApplyFilters?: ((filters: Record<string, FilterValue>) => void) | undefined
    onQuickCreateReset?: (() => void) | undefined
    onError?: ((error: Error) => void) | undefined
    initialSelectedKeys?: readonly string[] | undefined
    initialSelectionCohort?: Record<string, unknown> | null | undefined
    initialQuickCreateValues?: Record<string, unknown> | undefined
}

export interface UseTableActionsReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    selectedKeys: ComputedRef<string[]>
    selectedCount: ComputedRef<number>
    selectedRowsOnPage: ComputedRef<readonly TableRow<TCells>[]>
    selectedRowCache: Readonly<Ref<Record<string, TableRow<TCells>>>>
    selectAllMatching: Readonly<Ref<boolean>>
    excludedKeys: ComputedRef<string[]>
    activeSelectionCohort: ComputedRef<Record<string, unknown> | null>
    selectedTotals: ComputedRef<TableSummaries>
    isLoadingSelectionSummary: ComputedRef<boolean>
    isRowSelected: (row: TableRow<TCells>) => boolean
    isRowSelectable: (row: TableRow<TCells>) => boolean
    getRowDisabledReason: (row: TableRow<TCells>) => string | null
    toggleRowSelection: (row: TableRow<TCells>, checked?: boolean) => void
    setRowsSelection: (rows: readonly TableRow<TCells>[], checked: boolean) => void
    isAllOnPageSelected: ComputedRef<boolean>
    isSomeOnPageSelected: ComputedRef<boolean>
    toggleSelectAllOnPage: (checked?: boolean) => void
    enableSelectAllMatching: () => void
    clearSelection: () => void
    applySelectionPatch: (patch: AiDiagnosticSelectionPatch) => void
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
    validateActionFieldWithPrecognition: (opts: {
        fieldName: string
        isBulkEdit: boolean
        payload: ActionExecutionPayload
        currentErrors: Record<string, string[]>
        onUpdateErrors: (nextErrors: Record<string, string[]>) => void
    }) => Promise<boolean>
    executeConfirmedAiAction: (opts: {
        payload: ActionExecutionPayload
        isBulkEdit: boolean
        actionKey: string
        contextRowKey?: string | undefined
        onSuccess: () => void
        onAiConflict: (err: TableHttpError) => void
        onAiValidationError: (errors: Record<string, string[]>, rawError: TableHttpError) => void
        onUnhandledError: (err: Error) => void
    }) => Promise<boolean>
    closeActionDialog: () => void
    managedModal: Readonly<Ref<ManagedModalState<TCells> | null>>
    closeManagedModal: () => void
    bulkActionBatch: Readonly<Ref<BulkActionBatchStatus | null>>
    dismissBulkActionBatch: () => void
    lastBulkPartialFailures: Readonly<Ref<ActionPartialFailureMeta | null>>
    dismissBulkPartialFailures: () => void
    undoToasts: Readonly<Ref<readonly UndoToastItem[]>>
    registerUndoToast: (undo: UndoTokenPayload) => void
    executeUndo: (token: string) => Promise<void>
    dismissUndo: (token: string) => void
    actionToasts: Readonly<Ref<readonly ActionToastItem[]>>
    pushActionToast: (message: string, tone?: ActionToastTone, durationMs?: number) => string
    dismissActionToast: (id: string) => void
    quickCreateValues: Ref<Record<string, unknown>>
    quickCreateErrors: Readonly<Ref<Record<string, string[]>>>
    isCreatingRow: ComputedRef<boolean>
    validateQuickCreateField: (fieldName: string) => Promise<boolean>
    submitQuickCreate: () => Promise<boolean>
    applyQuickCreatePrefill: (
        values: Record<string, unknown>,
        errors: Record<string, string[]>,
    ) => void
    resetQuickCreate: (options?: { restorePrefill?: boolean | undefined }) => void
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
}

export {
    evaluateActionFieldCondition,
    isActionFieldRequired,
    isActionFieldVisible,
    resolveActionFieldOptions,
} from '../utils/actionFields'

function isQueuedResponse(res: ActionExecutionResponse): res is BulkActionQueuedResponse {
    return 'mode' in res && res.mode === 'queued'
}

function isDownloadResponse(res: ActionExecutionResponse): res is ActionDownloadResponse {
    return 'mode' in res && res.mode === 'download'
}

const DEFAULT_ACTION_TOAST_DURATION_MS = 3500

export function buildActionFieldInput(
    fields: readonly ActionSchema['fields'][number][],
    isBulkEdit: boolean,
    values: Record<string, unknown>,
    checkedFields: Record<string, boolean>,
): Record<string, unknown> {
    if (isBulkEdit) {
        const fieldsPayload: Record<string, unknown> = {}
        for (const field of fields) {
            if (checkedFields[field.name] === true && isActionFieldVisible(field, values)) {
                fieldsPayload[field.name] = values[field.name]
            }
        }
        return { fields: fieldsPayload }
    }

    const input: Record<string, unknown> = {}
    for (const field of fields) {
        if (isActionFieldVisible(field, values)) {
            input[field.name] = values[field.name]
        }
    }
    return input
}

export function normalizeActionFieldErrors(
    rawErrors: Record<string, string[]>,
    isBulkEdit: boolean,
): Record<string, string[]> {
    const normalized: Record<string, string[]> = {}
    const prefixes = isBulkEdit ? ['input.fields.', 'fields.'] : ['input.']
    for (const [key, messages] of Object.entries(rawErrors)) {
        if (key === 'input.fields') {
            normalized['_form'] = messages
            continue
        }
        const cleanKey = stripErrorKeyPrefix(key, prefixes)
        normalized[cleanKey] = messages
    }
    return normalized
}

export function useTableActions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseTableActionsOptions<TCells>,
): UseTableActionsReturn<TCells> {
    const selectAllMatching = shallowRef(false)
    const excludedKeySet = shallowRef<ReadonlySet<string>>(new Set())
    const pinnedCohort = shallowRef<Record<string, unknown> | null>(null)
    const selectedRowCache = shallowRef<Record<string, TableRow<TCells>>>({})

    const serverSelectionSummary = shallowRef<TableSummaries | null>(null)
    const serverSelectionSummaryCount = shallowRef<number | null>(null)
    const isLoadingSelectionSummary = shallowRef(false)
    let summarySeq = 0

    const pendingActionDialog = shallowRef<PendingActionDialogState<TCells> | null>(null)
    const actionModalValues = ref<Record<string, unknown>>({})
    const actionModalCheckedFields = ref<Record<string, boolean>>({})
    const actionModalErrors = shallowRef<Record<string, string[]>>({})
    const isSubmittingAction = shallowRef(false)
    const isLoadingActionProps = shallowRef(false)
    const selectionDrift = shallowRef<SelectionDriftConflict | null>(null)
    const actionDryRun = shallowRef<ActionDryRunState | null>(null)
    let actionPropsSeq = 0
    let dryRunSeq = 0
    let dryRunAbortController: AbortController | null = null
    let livePreviewDebounceTimer: ReturnType<typeof setTimeout> | undefined
    let lastDryRunInputSnapshot: string | null = null

    function clearLivePreviewDebounceTimer(): void {
        if (livePreviewDebounceTimer !== undefined) {
            clearTimeout(livePreviewDebounceTimer)
            livePreviewDebounceTimer = undefined
        }
    }

    function cancelInflightDryRun(): void {
        clearLivePreviewDebounceTimer()
        dryRunSeq++
        if (dryRunAbortController !== null) {
            dryRunAbortController.abort()
            dryRunAbortController = null
        }
    }

    const managedModal = shallowRef<ManagedModalState<TCells> | null>(null)
    let managedModalSeq = 0

    const bulkActionBatch = shallowRef<BulkActionBatchStatus | null>(null)
    const lastBulkPartialFailures = shallowRef<ActionPartialFailureMeta | null>(null)

    const undoToasts = shallowRef<readonly UndoToastItem[]>([])
    let undoTicker: ReturnType<typeof setInterval> | undefined

    const actionToasts = shallowRef<readonly ActionToastItem[]>([])
    const actionToastTimers = new Map<string, ReturnType<typeof setTimeout>>()
    let actionToastSeq = 0

    const quickCreateValues = ref<Record<string, unknown>>(
        buildQuickCreateFieldValues(
            options.schema.value.quick_create?.fields ?? [],
            options.initialQuickCreateValues,
        ),
    )
    const quickCreateErrors = shallowRef<Record<string, string[]>>({})
    const isCreatingRow = shallowRef(false)

    const compareModalRows = shallowRef<readonly TableRow<TCells>[] | null>(null)
    const compareModalOptions = shallowRef<CompareModalOpenOptions | null>(null)
    const printIframes = new Set<HTMLIFrameElement>()

    function clearPrintIframes(): void {
        for (const frame of printIframes) {
            frame.remove()
        }
        printIframes.clear()
    }

    function clearUndoTicker(): void {
        if (undoTicker !== undefined) {
            clearInterval(undoTicker)
            undoTicker = undefined
        }
    }

    function clearActionToastTimers(): void {
        for (const timer of actionToastTimers.values()) {
            clearTimeout(timer)
        }
        actionToastTimers.clear()
    }

    onScopeDispose(() => {
        clearUndoTicker()
        clearActionToastTimers()
        clearPrintIframes()
        cancelInflightDryRun()
        summarySeq++
        actionPropsSeq++
        managedModalSeq++
    })

    const flatBulkActions = computed(() =>
        flattenActions(options.schema.value.bulk_actions),
    )

    const bulkActionsWithMatchColumns = computed(() =>
        flatBulkActions.value.filter((action) => (action.match_columns?.length ?? 0) > 0),
    )

    function hasTableLevelCohortRules(sampleRow?: TableRow<TCells>): boolean {
        const sel = options.schema.value.selection
        if (sel.match_columns.length > 0 || sel.match_reason !== null) {
            return true
        }
        if (
            sampleRow &&
            Object.keys(sampleRow._selection_cohort ?? {}).length > 0 &&
            bulkActionsWithMatchColumns.value.length === 0
        ) {
            return true
        }
        return false
    }

    function extractTableCohortFromRow(row: TableRow<TCells>): Record<string, unknown> | null {
        if (!hasTableLevelCohortRules(row)) {
            return null
        }
        const rowCohort = row._selection_cohort ?? {}
        const matchCols = options.schema.value.selection.match_columns
        if (matchCols.length > 0) {
            const picked: Record<string, unknown> = {}
            for (const col of matchCols) {
                if (col in rowCohort) {
                    picked[col] = rowCohort[col]
                }
            }
            return Object.keys(picked).length > 0 ? picked : null
        }
        return Object.keys(rowCohort).length > 0 ? { ...rowCohort } : null
    }

    function resolveInitialTargetCohort(): Record<string, unknown> | null {
        const rawCohort = options.initialSelectionCohort
        if (
            rawCohort === null ||
            rawCohort === undefined ||
            typeof rawCohort !== 'object' ||
            Array.isArray(rawCohort) ||
            Object.keys(rawCohort).length === 0 ||
            !hasTableLevelCohortRules()
        ) {
            return null
        }
        const matchCols = options.schema.value.selection.match_columns
        if (matchCols.length > 0) {
            const picked: Record<string, unknown> = {}
            for (const col of matchCols) {
                if (Object.hasOwn(rawCohort, col)) {
                    picked[col] = rawCohort[col]
                }
            }
            return Object.keys(picked).length > 0 ? picked : null
        }
        return { ...rawCohort }
    }

    function seedInitialSelection(): void {
        const rawKeys = options.initialSelectedKeys
        if (!rawKeys || rawKeys.length === 0) {
            return
        }

        const seen = new Set<string>()
        const candidateKeys: string[] = []
        for (const key of rawKeys) {
            if (typeof key === 'string' && key !== '' && !seen.has(key)) {
                seen.add(key)
                candidateKeys.push(key)
            }
        }
        if (candidateKeys.length === 0) {
            return
        }

        const rowByKey = new Map<string, TableRow<TCells>>()
        for (const row of options.rows.value) {
            rowByKey.set(row._key, row)
        }

        let targetCohort = resolveInitialTargetCohort()
        const seeded: RowSelectionState = {}
        const seededCache: Record<string, TableRow<TCells>> = {}

        for (const key of candidateKeys) {
            const row = rowByKey.get(key)
            if (row !== undefined) {
                if (row._selectable === false) {
                    continue
                }
                if (targetCohort !== null && !cohortsMatch(row._selection_cohort, targetCohort)) {
                    continue
                }
                seeded[key] = true
                seededCache[key] = row
                if (targetCohort === null) {
                    const extracted = extractTableCohortFromRow(row)
                    if (extracted !== null) {
                        targetCohort = extracted
                    }
                }
            } else {
                seeded[key] = true
            }
        }

        if (Object.keys(seeded).length > 0) {
            options.rowSelection.value = seeded
            selectedRowCache.value = seededCache
            pinnedCohort.value = targetCohort
        }
    }

    seedInitialSelection()

    const selectedKeys = computed<string[]>(() => {
        if (selectAllMatching.value) {
            return []
        }
        return Object.entries(options.rowSelection.value)
            .filter(([, selected]) => selected === true)
            .map(([key]) => key)
    })

    const excludedKeys = computed<string[]>(() =>
        selectAllMatching.value ? Array.from(excludedKeySet.value) : [],
    )

    const selectedRowsOnPage = computed<readonly TableRow<TCells>[]>(() =>
        options.rows.value.filter((row) => isRowSelected(row)),
    )

    const activeSelectionCohort = computed<Record<string, unknown> | null>(() => {
        if (pinnedCohort.value !== null) {
            return pinnedCohort.value
        }
        if (!selectAllMatching.value && selectedKeys.value.length > 0) {
            const firstVisible = options.rows.value.find(
                (row) => options.rowSelection.value[row._key] === true,
            )
            if (firstVisible) {
                return extractTableCohortFromRow(firstVisible)
            }
        }
        return null
    })

    watch(
        () => [selectedKeys.value, selectAllMatching.value, options.rows.value] as const,
        ([keys, allMatching, currentRows]) => {
            if (!allMatching && keys.length === 0) {
                pinnedCohort.value = null
                return
            }
            if (pinnedCohort.value === null && !allMatching && keys.length > 0) {
                const firstVisible = currentRows.find(
                    (row) => options.rowSelection.value[row._key] === true,
                )
                if (firstVisible) {
                    const extracted = extractTableCohortFromRow(firstVisible)
                    if (extracted !== null) {
                        pinnedCohort.value = extracted
                    }
                }
            }
        },
        { immediate: true },
    )

        watch(
            () => [options.rows.value, selectedKeys.value, selectAllMatching.value] as const,
            ([currentRows, keys, allMatching]) => {
                if (allMatching) {
                    return
                }
                const keySet = new Set(keys)
                const nextCache: Record<string, TableRow<TCells>> = {}
                let changed = false

                for (const [cachedKey, cachedRow] of Object.entries(selectedRowCache.value)) {
                    if (keySet.has(cachedKey)) {
                        nextCache[cachedKey] = cachedRow
                    } else {
                        changed = true
                    }
                }

                for (const row of currentRows) {
                    if (keySet.has(row._key) && nextCache[row._key] !== row) {
                        nextCache[row._key] = row
                        changed = true
                    }
                }

                if (changed) {
                    selectedRowCache.value = nextCache
                }
            },
            { immediate: true, flush: 'sync' },
        )

        const selectedCount = computed<number>(() => {
        if (selectAllMatching.value) {
            if (serverSelectionSummaryCount.value !== null) {
                return serverSelectionSummaryCount.value
            }
            if (options.meta.value.total !== null) {
                return Math.max(0, options.meta.value.total - excludedKeySet.value.size)
            }
            return options.rows.value.filter(
                (row) => isRowSelectable(row) && !excludedKeySet.value.has(row._key),
            ).length
        }
        return selectedKeys.value.length
    })

    function isRowSelectableWithCohort(
        row: TableRow<TCells>,
        cohort: Record<string, unknown> | null,
    ): boolean {
        if (row._selectable === false) {
            return false
        }
        if (cohort !== null && !cohortsMatch(row._selection_cohort, cohort)) {
            return false
        }
        return true
    }

    function isRowSelectable(row: TableRow<TCells>): boolean {
        return isRowSelectableWithCohort(row, activeSelectionCohort.value)
    }

    function getRowDisabledReason(row: TableRow<TCells>): string | null {
        if (row._selectable === false) {
            return row._unselectable_reason ?? 'This row cannot be selected.'
        }
        if (
            activeSelectionCohort.value !== null &&
            !cohortsMatch(row._selection_cohort, activeSelectionCohort.value)
        ) {
            return (
                options.schema.value.selection.match_reason ??
                translate(options.schema.value, options.pluginTranslator, 'selection.incompatible')
            )
        }
        return null
    }

    function isRowSelected(row: TableRow<TCells>): boolean {
        if (selectAllMatching.value) {
            return isRowSelectable(row) && !excludedKeySet.value.has(row._key)
        }
        return options.rowSelection.value[row._key] === true
    }

    function syncPageSelectionForAllMatching(): void {
        if (!selectAllMatching.value) {
            return
        }
        const next: RowSelectionState = {}
        for (const row of options.rows.value) {
            if (isRowSelectable(row) && !excludedKeySet.value.has(row._key)) {
                next[row._key] = true
            }
        }
        options.rowSelection.value = next
    }

    function setRowsSelection(targetRows: readonly TableRow<TCells>[], checked: boolean): void {
        if (targetRows.length === 0) {
            return
        }

        if (selectAllMatching.value) {
            const nextExcluded = new Set(excludedKeySet.value)
            let changed = false
            for (const row of targetRows) {
                if (!isRowSelectable(row)) {
                    continue
                }
                if (checked) {
                    if (nextExcluded.delete(row._key)) {
                        changed = true
                    }
                } else if (!nextExcluded.has(row._key)) {
                    nextExcluded.add(row._key)
                    changed = true
                }
            }
            if (changed) {
                excludedKeySet.value = nextExcluded
                syncPageSelectionForAllMatching()
            }
            return
        }

        const nextSelection: RowSelectionState = { ...options.rowSelection.value }
        const nextCache = { ...selectedRowCache.value }
        let changed = false

        if (checked) {
            let targetCohort = activeSelectionCohort.value
            for (const row of targetRows) {
                if (targetCohort === null && Object.keys(nextSelection).length === 0) {
                    if (row._selectable === false) {
                        continue
                    }
                    const extracted = extractTableCohortFromRow(row)
                    if (extracted !== null) {
                        targetCohort = extracted
                        pinnedCohort.value = extracted
                    }
                }
                if (!isRowSelectableWithCohort(row, targetCohort)) {
                    continue
                }
                if (nextSelection[row._key] !== true || nextCache[row._key] !== row) {
                    changed = true
                }
                nextSelection[row._key] = true
                nextCache[row._key] = row
            }
        } else {
            for (const row of targetRows) {
                if (row._key in nextSelection || row._key in nextCache) {
                    changed = true
                }
                delete nextSelection[row._key]
                delete nextCache[row._key]
            }
            if (Object.keys(nextSelection).length === 0) {
                pinnedCohort.value = null
            }
        }

        if (changed) {
            selectedRowCache.value = nextCache
            options.rowSelection.value = nextSelection
        }
    }

    function toggleRowSelection(row: TableRow<TCells>, checked?: boolean): void {
        const currentlySelected = isRowSelected(row)
        const nextChecked = checked ?? !currentlySelected
        setRowsSelection([row], nextChecked)
    }

    const selectableRowsOnPage = computed(() =>
        options.rows.value.filter((row) => isRowSelectable(row)),
    )

    const isAllOnPageSelected = computed(() => {
        const selectable = selectableRowsOnPage.value
        return selectable.length > 0 && selectable.every((row) => isRowSelected(row))
    })

    const isSomeOnPageSelected = computed(
        () => !isAllOnPageSelected.value && selectableRowsOnPage.value.some((row) => isRowSelected(row)),
    )

    function toggleSelectAllOnPage(checked?: boolean): void {
        const nextChecked = checked ?? !isAllOnPageSelected.value

        if (selectAllMatching.value) {
            const nextExcluded = new Set(excludedKeySet.value)
            for (const row of options.rows.value) {
                if (!isRowSelectable(row)) {
                    continue
                }
                if (nextChecked) {
                    nextExcluded.delete(row._key)
                } else {
                    nextExcluded.add(row._key)
                }
            }
            excludedKeySet.value = nextExcluded
            syncPageSelectionForAllMatching()
            return
        }

        const nextSelection: RowSelectionState = { ...options.rowSelection.value }
        const nextCache = { ...selectedRowCache.value }
        if (!nextChecked) {
            for (const row of options.rows.value) {
                delete nextSelection[row._key]
                delete nextCache[row._key]
            }
            if (Object.keys(nextSelection).length === 0) {
                pinnedCohort.value = null
            }
            selectedRowCache.value = nextCache
            options.rowSelection.value = nextSelection
            return
        }

        let targetCohort = activeSelectionCohort.value
        if (targetCohort === null) {
            const firstSelectable = options.rows.value.find((row) => row._selectable !== false)
            if (firstSelectable) {
                targetCohort = extractTableCohortFromRow(firstSelectable)
                if (targetCohort !== null) {
                    pinnedCohort.value = targetCohort
                }
            }
        }

        for (const row of options.rows.value) {
            if (isRowSelectableWithCohort(row, targetCohort)) {
                nextSelection[row._key] = true
                nextCache[row._key] = row
            }
        }
        selectedRowCache.value = nextCache
        options.rowSelection.value = nextSelection
    }

    function enableSelectAllMatching(): void {
        if (
            !options.schema.value.capabilities.select_all_matching ||
            !options.schema.value.selection.select_all_matching
        ) {
            return
        }
        selectAllMatching.value = true
        excludedKeySet.value = new Set()
        selectedRowCache.value = {}
        syncPageSelectionForAllMatching()
    }

    function clearSelection(): void {
        selectAllMatching.value = false
        excludedKeySet.value = new Set()
        selectedRowCache.value = {}
        options.rowSelection.value = {}
        pinnedCohort.value = null
        serverSelectionSummary.value = null
        serverSelectionSummaryCount.value = null
        summarySeq++
    }

    function derivePinnedCohort(
        selection: RowSelectionState,
        cache: Record<string, TableRow<TCells>>,
    ): Record<string, unknown> | null {
        for (const row of options.rows.value) {
            if (selection[row._key] === true) {
                const cohort = extractTableCohortFromRow(row)
                if (cohort !== null) {
                    return cohort
                }
            }
        }
        for (const [key, isSelected] of Object.entries(selection)) {
            if (!isSelected) {
                continue
            }
            const cachedRow = cache[key]
            if (cachedRow) {
                const cohort = extractTableCohortFromRow(cachedRow)
                if (cohort !== null) {
                    return cohort
                }
            }
        }
        return null
    }

    function applySelectionPatch(patch: AiDiagnosticSelectionPatch): void {
        if (patch.operation === 'deselect_rows') {
            if (selectAllMatching.value) {
                const nextExcluded = new Set(excludedKeySet.value)
                for (const key of patch.row_keys) {
                    if (key !== '') {
                        nextExcluded.add(key)
                    }
                }
                excludedKeySet.value = nextExcluded
                syncPageSelectionForAllMatching()
                return
            }

            const nextSelection: RowSelectionState = { ...options.rowSelection.value }
            const nextCache: Record<string, TableRow<TCells>> = { ...selectedRowCache.value }
            for (const key of patch.row_keys) {
                delete nextSelection[key]
                delete nextCache[key]
            }

            const hasAny = Object.values(nextSelection).some((selected) => selected === true)
            pinnedCohort.value = hasAny ? derivePinnedCohort(nextSelection, nextCache) : null
            selectedRowCache.value = nextCache
            options.rowSelection.value = nextSelection
            return
        }

        if (patch.operation === 'keep_rows') {
            const rowByKey = new Map<string, TableRow<TCells>>()
            for (const row of options.rows.value) {
                rowByKey.set(row._key, row)
            }

            const nextSelection: RowSelectionState = {}
            const nextCache: Record<string, TableRow<TCells>> = {}
            for (const key of patch.row_keys) {
                if (key === '') {
                    continue
                }
                nextSelection[key] = true
                const row = rowByKey.get(key) ?? selectedRowCache.value[key]
                if (row !== undefined) {
                    nextCache[key] = row
                }
            }

            excludedKeySet.value = new Set()
            pinnedCohort.value =
                Object.keys(nextSelection).length > 0
                    ? derivePinnedCohort(nextSelection, nextCache)
                    : null
            selectedRowCache.value = nextCache
            options.rowSelection.value = nextSelection
            selectAllMatching.value = false
        }
    }

    const isSinglePageSelection = computed(() => {
        if (selectAllMatching.value) {
            return false
        }
        const pageKeySet = new Set(options.rows.value.map((row) => row._key))
        return selectedKeys.value.every((key) => pageKeySet.has(key))
    })

    function computeClientSelectionSummaries(): TableSummaries {
        const summaryColumns = options.schema.value.selection.summaries
        const selectedRows = selectedRowsOnPage.value
        if (summaryColumns.length === 0 || selectedRows.length === 0) {
            return {}
        }

        const output: TableSummaries = {}
        for (const colKey of summaryColumns) {
            const templateItems = options.payloadSummaries.value[colKey]
            const colSchema = options.schema.value.columns.find((col) => col.key === colKey)
            const specs =
                templateItems && templateItems.length > 0
                    ? templateItems
                    : [{ key: 'sum', label: colSchema?.label ?? colKey, value: null, scope: 'page' as const }]

            let stats: NumericColumnStats | null = null
            const items: TableSummaryItem[] = []
            for (const spec of specs) {
                let computedValue: number | null = null
                if (spec.key === 'count') {
                    computedValue = selectedRows.length
                } else if (
                    spec.key === 'sum' ||
                    spec.key === 'avg' ||
                    spec.key === 'average' ||
                    spec.key === 'min' ||
                    spec.key === 'max'
                ) {
                    stats ??= computeNumericColumnStats(selectedRows, colKey)
                    switch (spec.key) {
                        case 'sum':
                            computedValue = stats.sum
                            break
                        case 'avg':
                        case 'average':
                            computedValue = stats.avg
                            break
                        case 'min':
                            computedValue = stats.min
                            break
                        case 'max':
                            computedValue = stats.max
                            break
                    }
                }
                items.push({
                    key: spec.key,
                    label: spec.label,
                    value: computedValue,
                    scope: 'page',
                })
            }
            output[colKey] = items
        }

        return output
    }

    async function fetchServerSelectionSummary(): Promise<void> {
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint || !options.schema.value.capabilities.selection_summaries) {
            return
        }

        const seq = ++summarySeq
        isLoadingSelectionSummary.value = true

        try {
            const res = await options.transport.mutateSet<SelectionSummaryResponse>(setEndpoint, {
                operation: 'selection_summary',
                select_all_matching: selectAllMatching.value,
                keys: selectAllMatching.value ? [] : selectedKeys.value,
                excluded_keys: selectAllMatching.value ? excludedKeys.value : [],
                ...(activeSelectionCohort.value !== null
                    ? { cohort: activeSelectionCohort.value }
                    : {}),
                ...(selectAllMatching.value
                    ? { query: toNonPaginatedQueryState(options.queryState.value) }
                    : {}),
            })
            if (seq !== summarySeq) {
                return
            }
            serverSelectionSummary.value = res.summaries
            serverSelectionSummaryCount.value = res.count
        } catch {
            // Keep UI responsive even if summary call fails transiently.
        } finally {
            if (seq === summarySeq) {
                isLoadingSelectionSummary.value = false
            }
        }
    }

    watch(
        () => {
            if (!options.schema.value.capabilities.selection_summaries) {
                return null
            }
            const allMatching = selectAllMatching.value
            const keys = selectedKeys.value
            if ((!allMatching && keys.length === 0) || isSinglePageSelection.value) {
                return 'idle'
            }
            return [
                allMatching ? '1' : '0',
                keys.join(','),
                excludedKeys.value.join(','),
                JSON.stringify(activeSelectionCohort.value),
                JSON.stringify(toNonPaginatedQueryState(options.queryState.value)),
            ].join('|')
        },
        (nextKey) => {
            if (nextKey === null || nextKey === 'idle') {
                summarySeq++
                isLoadingSelectionSummary.value = false
                serverSelectionSummary.value = null
                serverSelectionSummaryCount.value = null
                return
            }

            void fetchServerSelectionSummary()
        },
        { immediate: true },
    )

    const selectedTotals = computed<TableSummaries>(() => {
        if (!options.schema.value.capabilities.selection_summaries || selectedCount.value === 0) {
            return {}
        }
        if (isSinglePageSelection.value) {
            return computeClientSelectionSummaries()
        }
        return serverSelectionSummary.value ?? {}
    })

    function getBulkActionDisabledReason(action: ActionSchema): string | null {
        if (action.type === 'group') {
            return action.actions.some((child) => canRunBulkAction(child))
                ? null
                : 'No actions available for the current selection.'
        }

        if (selectedCount.value === 0) {
            return 'Select at least one row.'
        }

        if (
            (action.merge_config != null ||
                (action.type === 'modal' && action.modal.component === 'tabula:merge-records')) &&
            selectAllMatching.value === true
        ) {
            return translate(
                options.schema.value,
                options.pluginTranslator,
                'merge.errors.select_explicit_rows',
            )
        }

        if (action.min_rows !== undefined && selectedCount.value < action.min_rows) {
            return translate(
                options.schema.value,
                options.pluginTranslator,
                'selection.min_rows',
                { min: action.min_rows },
            )
        }

        if (action.max_records !== undefined && selectedCount.value > action.max_records) {
            return `Maximum ${action.max_records} records allowed.`
        }

        if (action.dry_run?.skip_ineligible !== true && action.allow_partial_failures !== true) {
            for (const row of selectedRowsOnPage.value) {
                if (row._bulk_actions !== undefined && !row._bulk_actions.includes(action.key)) {
                    return 'Some selected rows are ineligible for this action.'
                }
            }
        }

        if (action.match_columns && action.match_columns.length > 0) {
            const visibleSelected = selectedRowsOnPage.value
            const first = visibleSelected[0]
            if (first) {
                const baselineCohort = first._selection_cohort ?? {}
                for (const row of visibleSelected) {
                    const rowCohort = row._selection_cohort ?? {}
                    for (const col of action.match_columns) {
                        if (rowCohort[col] !== baselineCohort[col]) {
                            return (
                                action.match_reason ??
                                options.schema.value.selection.match_reason ??
                                translate(
                                    options.schema.value,
                                    options.pluginTranslator,
                                    'selection.incompatible',
                                )
                            )
                        }
                    }
                }
            }
        }

        return null
    }

    function canRunBulkAction(action: ActionSchema): boolean {
        return getBulkActionDisabledReason(action) === null
    }

    function registerUndoToast(undo: UndoTokenPayload): void {
        const parsedMs = Date.parse(undo.expires_at)
        const expiresAtMs = Number.isFinite(parsedMs) ? parsedMs : Date.now() + 30_000
        const remainingSeconds = Math.max(0, Math.ceil((expiresAtMs - Date.now()) / 1000))
        if (remainingSeconds <= 0) {
            return
        }

        const nextItem: UndoToastItem = {
            token: undo.token,
            label: undo.label,
            expiresAt: undo.expires_at,
            expiresAtMs,
            remainingSeconds,
            isExecuting: false,
            error: null,
        }

        undoToasts.value = [
            ...undoToasts.value.filter((item) => item.token !== undo.token),
            nextItem,
        ]

        if (undoTicker === undefined) {
            undoTicker = setInterval(() => {
                const now = Date.now()
                const updated: UndoToastItem[] = []
                for (const item of undoToasts.value) {
                    const remaining = Math.max(0, Math.ceil((item.expiresAtMs - now) / 1000))
                    if (remaining > 0 || item.isExecuting) {
                        updated.push({ ...item, remainingSeconds: remaining })
                    }
                }
                undoToasts.value = updated
                if (updated.length === 0) {
                    clearUndoTicker()
                }
            }, 1000)
        }
    }

    function dismissUndo(token: string): void {
        undoToasts.value = undoToasts.value.filter((item) => item.token !== token)
        if (undoToasts.value.length === 0) {
            clearUndoTicker()
        }
    }

    function dismissActionToast(id: string): void {
        const timer = actionToastTimers.get(id)
        if (timer !== undefined) {
            clearTimeout(timer)
            actionToastTimers.delete(id)
        }
        actionToasts.value = actionToasts.value.filter((item) => item.id !== id)
    }

    function pushActionToast(
        message: string,
        tone: ActionToastTone = 'success',
        durationMs = DEFAULT_ACTION_TOAST_DURATION_MS,
    ): string {
        const id = `action-toast-${++actionToastSeq}`
        actionToasts.value = [...actionToasts.value, { id, message, tone }]
        const timer = setTimeout(() => {
            dismissActionToast(id)
        }, durationMs)
        actionToastTimers.set(id, timer)
        return id
    }

    async function handleActionResult(
        result: ActionResult,
        contextRowKey?: string,
        scope?: 'table' | 'row' | 'detail' | 'bulk',
    ): Promise<void> {
        const partialFailures = extractPartialFailures(result)
        if (partialFailures !== null) {
            lastBulkPartialFailures.value = partialFailures
        } else if (scope === 'bulk') {
            lastBulkPartialFailures.value = null
        }

        if (result.clear_selection) {
            clearSelection()
        }

        if (result.refresh === 'row' && result.row) {
            options.connection.patchRow(result.row._key, result.row as TableRow<TCells>)
        } else if (result.refresh === 'detail') {
            if (result.row) {
                options.connection.patchRow(result.row._key, result.row as TableRow<TCells>)
            }
            const targetKey = result.row?._key ?? contextRowKey
            if (targetKey) {
                await options.onRefreshDetail?.(targetKey)
            }
        } else if (result.refresh === 'table') {
            await options.connection.refresh({ forceWriteConnection: true })
        }

        if (result.undo) {
            registerUndoToast(result.undo)
        }

        if (result.download) {
            triggerUrlDownload(result.download)
        }

        if (result.redirect) {
            const safeRedirect = sanitizeSafeUrl(result.redirect)
            if (safeRedirect) {
                if (
                    options.schema.value.transport === 'inertia' &&
                    typeof router?.visit === 'function'
                ) {
                    router.visit(safeRedirect)
                } else if (typeof window !== 'undefined') {
                    window.location.assign(safeRedirect)
                }
            }
        }

        options.onActionResult?.(result)
    }

    async function executeUndo(token: string): Promise<void> {
        const actionEndpoint = options.endpoints.value.action
        if (!actionEndpoint) {
            throw new Error('Table action endpoint is not configured.')
        }

        undoToasts.value = undoToasts.value.map((item) =>
            item.token === token ? { ...item, isExecuting: true, error: null } : item,
        )

        try {
            const response = await options.transport.executeAction(
                actionEndpoint,
                { scope: 'undo', token },
                { idempotencyKey: generateIdempotencyKey() },
            )
            dismissUndo(token)
            if (!isQueuedResponse(response) && !isDownloadResponse(response)) {
                await handleActionResult(response)
            }
        } catch (err) {
            const msg = resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.pluginTranslator,
                'errors.generic',
            )
            undoToasts.value = undoToasts.value.map((item) =>
                item.token === token ? { ...item, isExecuting: false, error: msg } : item,
            )
            options.onError?.(err instanceof Error ? err : new Error(msg))
        }
    }

    const batchPoller = useStatusPoller<BulkActionBatchStatus>({
        fetchStatus: (statusUrl) => options.transport.pollActionStatus(statusUrl),
        isTerminal: (status) => status.status === 'completed' || status.status === 'failed',
        onProgress: (status) => {
            bulkActionBatch.value = status
        },
        onTerminal: async (status) => {
            bulkActionBatch.value = status
            if (status.status === 'completed') {
                if (status.result) {
                    await handleActionResult(status.result, undefined, 'bulk')
                } else {
                    lastBulkPartialFailures.value = null
                    clearSelection()
                    await options.connection.refresh({ forceWriteConnection: true })
                }
            }
        },
        onError: (errObj) => {
            if (bulkActionBatch.value) {
                bulkActionBatch.value = {
                    ...bulkActionBatch.value,
                    status: 'failed',
                    error: resolveHttpErrorMessage(
                        errObj,
                        options.schema.value,
                        options.pluginTranslator,
                        'errors.generic',
                    ),
                }
            }
            options.onError?.(errObj)
        },
    })

    function startBatchPolling(queued: BulkActionQueuedResponse): void {
        bulkActionBatch.value = {
            batch_id: queued.batch_id,
            status: queued.status,
            processed_rows: 0,
            total_rows: queued.total_rows,
            message: null,
            error: null,
        }
        batchPoller.startPolling(queued.status_url, queued.poll_interval_ms)
    }

    function dismissBulkActionBatch(): void {
        batchPoller.cancelPolling()
        bulkActionBatch.value = null
    }

    function dismissBulkPartialFailures(): void {
        lastBulkPartialFailures.value = null
    }

    function openCompareModal(
        targetRows?: readonly TableRow<TCells>[],
        modalOptions?: CompareModalOpenOptions,
    ): void {
        const source = targetRows ? [...targetRows] : [...selectedRowsOnPage.value]
        if (source.length === 0) {
            return
        }
        const rawMax = modalOptions?.maxRows
        const resolvedMax =
            typeof rawMax === 'number' && Number.isFinite(rawMax)
                ? Math.max(2, Math.min(6, Math.trunc(rawMax)))
                : 4
        compareModalOptions.value = modalOptions ? { ...modalOptions } : null
        compareModalRows.value = source.slice(0, resolvedMax)
    }

    function closeCompareModal(): void {
        compareModalRows.value = null
        compareModalOptions.value = null
    }

    const merge = useTableMerge<TCells>({
        schema: options.schema,
        endpoints: options.endpoints,
        transport: options.transport,
        connection: options.connection,
        pluginTranslator: options.pluginTranslator,
        clearSelection,
        onActionResult: options.onActionResult,
        pushActionToast,
        onError: options.onError,
    })

    function collectSelectedMergeRows(): TableRow<TCells>[] {
        const rowByKey = new Map<string, TableRow<TCells>>()
        for (const pageRow of options.rows.value) {
            rowByKey.set(pageRow._key, pageRow)
        }
        const collected: TableRow<TCells>[] = []
        for (const key of selectedKeys.value) {
            const resolved = rowByKey.get(key) ?? selectedRowCache.value[key]
            if (resolved !== undefined) {
                collected.push(resolved)
            } else {
                collected.push({ _key: key, cells: {} as TCells, meta: {} })
            }
        }
        return collected
    }

    async function openMergeModal(
        action: ActionSchema,
        targetRows?: readonly TableRow<TCells>[],
    ): Promise<void> {
        if (action.type !== 'modal') {
            return
        }
        const rowsToMerge =
            targetRows !== undefined ? [...targetRows] : collectSelectedMergeRows()
        await merge.open(action, rowsToMerge)
    }

    function closeMergeModal(): void {
        merge.close()
    }

    function openCompareFromPayload(
        candidateRows: readonly TableRow<TCells>[],
        payload: Record<string, unknown>,
    ): void {
        const minRows = Math.max(2, Number(payload['min_rows'] ?? 2) || 2)
        const maxRows = Math.max(minRows, Math.min(6, Number(payload['max_rows'] ?? 4) || 4))
        if (candidateRows.length < minRows) {
            return
        }
        const compareColumns = Array.isArray(payload['compare_columns'])
            ? payload['compare_columns'].filter((col): col is string => typeof col === 'string')
            : null
        openCompareModal(candidateRows, {
            highlightDifferencesOnly: Boolean(payload['differences_only']),
            compareColumns,
            maxRows,
        })
    }

    async function runBuiltInFrontendAction(
        action: ActionSchema,
        eventName: string,
        event: FrontendActionEvent<TCells>,
        row?: TableRow<TCells>,
    ): Promise<void> {
        if (
            eventName === 'tabula:copy-to-clipboard' ||
            eventName === 'tabula:clipboard' ||
            eventName === 'clipboard'
        ) {
            const rowMeta = row?._action_meta?.[action.key]
            const colKey =
                typeof event.data['column'] === 'string' ? event.data['column'] : null
            const rawCopy =
                rowMeta?.copy ??
                event.data['copy'] ??
                event.data['value'] ??
                event.data['text'] ??
                (colKey !== null && row ? row.cells[colKey] : undefined)

            if (rawCopy !== undefined && rawCopy !== null) {
                const copied = await copyTextToClipboard(String(rawCopy))
                if (copied) {
                    const message =
                        typeof event.data['message'] === 'string' &&
                        event.data['message'].trim() !== ''
                            ? event.data['message']
                            : 'Copied to clipboard.'
                    pushActionToast(message, 'success')
                    options.onActionResult?.({
                        ok: true,
                        status: 'success',
                        message,
                        refresh: 'none',
                        clear_selection: false,
                        redirect: null,
                        download: null,
                        undo: null,
                        row: null,
                        meta: {},
                    })
                }
            }
            return
        }

        if (eventName === 'tabula:filter-by-row' || eventName === 'filter-by-row') {
            const rowMeta = row?._action_meta?.[action.key]
            const resolvedFilters: Record<string, FilterValue> = {}

            if (rowMeta?.filters && typeof rowMeta.filters === 'object') {
                Object.assign(resolvedFilters, rowMeta.filters)
            } else if (
                event.data['filters'] !== null &&
                typeof event.data['filters'] === 'object' &&
                !Array.isArray(event.data['filters'])
            ) {
                Object.assign(
                    resolvedFilters,
                    event.data['filters'] as Record<string, FilterValue>,
                )
            } else if (row) {
                const colMap = event.data['columns']
                if (Array.isArray(colMap)) {
                    for (const entry of colMap) {
                        if (typeof entry === 'string') {
                            const val = row.cells[entry]
                            if (val !== undefined) {
                                resolvedFilters[entry] = val as FilterValue
                            }
                        } else if (entry !== null && typeof entry === 'object') {
                            const item = entry as Record<string, unknown>
                            const colKey =
                                typeof item['column'] === 'string' ? item['column'] : null
                            const filterKey =
                                typeof item['filter'] === 'string' ? item['filter'] : colKey
                            if (colKey && filterKey && row.cells[colKey] !== undefined) {
                                resolvedFilters[filterKey] = row.cells[colKey] as FilterValue
                            }
                        }
                    }
                } else if (typeof event.data['column'] === 'string') {
                    const colKey = event.data['column']
                    const filterKey =
                        typeof event.data['filter'] === 'string' ? event.data['filter'] : colKey
                    if (row.cells[colKey] !== undefined) {
                        resolvedFilters[filterKey] = row.cells[colKey] as FilterValue
                    }
                }
            }

            if (Object.keys(resolvedFilters).length > 0) {
                options.onApplyFilters?.(resolvedFilters)
            }
            return
        }

        if (eventName === 'tabula:print-row' || eventName === 'print-row') {
            const rowMeta = row?._action_meta?.[action.key]
            const rawUrl = rowMeta?.url ?? event.data['url']
            if (typeof rawUrl === 'string' && rawUrl.trim() !== '') {
                const safeUrl = sanitizeSafeUrl(rawUrl)
                if (
                    safeUrl === '' ||
                    !isSameOriginSafeUrl(safeUrl) ||
                    typeof document === 'undefined'
                ) {
                    return
                }
                const iframe = document.createElement('iframe')
                iframe.setAttribute('aria-hidden', 'true')
                iframe.setAttribute('data-tabula-print-frame', 'true')
                iframe.style.position = 'fixed'
                iframe.style.width = '0'
                iframe.style.height = '0'
                iframe.style.border = '0'
                iframe.style.visibility = 'hidden'
                iframe.src = safeUrl
                printIframes.add(iframe)
                iframe.addEventListener(
                    'load',
                    () => {
                        try {
                            iframe.contentWindow?.focus()
                            iframe.contentWindow?.print()
                        } catch {
                            // Ignore cross-origin print restrictions cleanly.
                        }
                    },
                    { once: true },
                )
                document.body.appendChild(iframe)
                return
            }

            if (typeof window !== 'undefined' && typeof window.print === 'function') {
                window.print()
            }
            return
        }

        if (eventName === 'tabula:compare-rows' || eventName === 'compare-rows') {
            const candidateRows =
                event.selectedRows && event.selectedRows.length > 0
                    ? event.selectedRows
                    : selectedRowsOnPage.value
            openCompareFromPayload(candidateRows, event.data)
        }
    }

    async function dispatchFrontendAction(
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
        input?: Record<string, unknown>,
    ): Promise<void> {
        const frontendCfg = action.type === 'frontend' ? action.frontend : null
        const eventName = frontendCfg?.event || action.key
        const rowMetaData = row?._action_meta?.[action.key]?.data ?? {}
        const mergedData = {
            ...(frontendCfg?.data ?? {}),
            ...rowMetaData,
        }

        const event: FrontendActionEvent<TCells> = {
            action: action.key,
            event: eventName,
            scope,
            data: mergedData,
            ...(row !== undefined ? { row } : {}),
            ...(scope === 'bulk'
                ? {
                      selectedRows: [...selectedRowsOnPage.value],
                      selectedKeys: [...selectedKeys.value],
                      isAllMatchingSelected: selectAllMatching.value,
                  }
                : {}),
            ...(input !== undefined ? { input } : {}),
            refresh: async () => {
                await options.connection.refresh({ forceWriteConnection: true })
            },
            clearSelection,
        }

        const specificHandler =
            options.frontendActions?.[action.key] ?? options.frontendActions?.[eventName]
        if (specificHandler) {
            await specificHandler(event)
        } else {
            await runBuiltInFrontendAction(action, eventName, event, row)
        }
        if (options.onFrontendAction) {
            await options.onFrontendAction(event)
        }
    }

    async function dispatchRouteAction(
        action: Extract<ActionSchema, { type: 'route' }>,
        row?: TableRow<TCells>,
        input?: Record<string, unknown>,
    ): Promise<void> {
        const rowMeta = row?._action_meta?.[action.key]
        const url = sanitizeSafeUrl(rowMeta?.url ?? action.route.url)
        if (!url) {
            return
        }

        const payload: Record<string, unknown> = {
            ...(action.route.payload ?? {}),
            ...(rowMeta?.payload ?? {}),
            ...(input ?? {}),
        }
        const method = action.route.method
        const dispatch = action.route.dispatch
        const refreshAfter = action.route.refresh_after

        if (action.route.open_in_new_tab) {
            if (typeof window !== 'undefined') {
                window.open(url, '_blank', 'noopener,noreferrer')
            }
            return
        }

        if (dispatch === 'browser') {
            if (typeof window !== 'undefined') {
                window.location.assign(url)
            }
            return
        }

        if (dispatch === 'download') {
            const res = await options.httpClient.request<Blob>({
                url,
                method,
                ...(method !== 'GET' ? { body: payload } : {}),
                responseType: 'blob',
            })
            triggerBlobDownload(res.data, `${action.key}.bin`)
            return
        }

        if (dispatch === 'fetch') {
            await options.httpClient.request({
                url,
                method,
                ...(method !== 'GET' ? { body: payload, idempotencyKey: generateIdempotencyKey() } : {}),
            })
            if (refreshAfter) {
                await options.connection.refresh({ forceWriteConnection: true })
            }
            return
        }

        if (typeof router?.visit === 'function') {
            router.visit(url, {
                method: method.toLowerCase() as 'get' | 'post' | 'put' | 'patch' | 'delete',
                data: payload as Record<string, string | number | boolean | null>,
                preserveScroll: true,
                ...(refreshAfter
                    ? {
                          onSuccess: () => {
                              void options.connection.refresh({ forceWriteConnection: true })
                          },
                      }
                    : {}),
            })
        } else if (typeof window !== 'undefined') {
            window.location.assign(url)
        }
    }

    async function openModalAction(
        action: ModalActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
    ): Promise<void> {
        const seq = ++managedModalSeq
        const rowMeta = row?._action_meta?.[action.key]
        const baseProps: Record<string, unknown> = {
            ...(action.modal.props ?? {}),
            ...(rowMeta?.props ?? {}),
        }
        if (action.modal.component === 'tabula:compare-rows') {
            openCompareFromPayload(selectedRowsOnPage.value, baseProps)
            return
        }
        if (action.modal.component === 'tabula:merge-records' && scope === 'bulk') {
            await openMergeModal(action)
            return
        }
        const presentation = action.modal.presentation ?? 'modal'
        const drawerWidth = action.modal.drawer_width ?? 'lg'
        const modalEndpoint = options.endpoints.value.action_modal

        if (action.modal.lazy && modalEndpoint) {
            managedModal.value = {
                action,
                scope,
                ...(row !== undefined ? { row } : {}),
                component: action.modal.component,
                presentation,
                drawerWidth,
                props: baseProps,
                isLoading: true,
                error: null,
            }

            try {
                const url = buildActionModalUrl(modalEndpoint, action.key, row?._key)
                const lazyProps = await options.transport.fetchActionModalProps(url)
                if (seq !== managedModalSeq || !managedModal.value) {
                    return
                }
                managedModal.value = {
                    ...managedModal.value,
                    props:
                        action.modal.component === 'tabula:table-modal'
                            ? { ...baseProps, tableInitial: lazyProps }
                            : { ...baseProps, ...lazyProps },
                    isLoading: false,
                }
            } catch (err) {
                if (seq !== managedModalSeq || !managedModal.value) {
                    return
                }
                managedModal.value = {
                    ...managedModal.value,
                    isLoading: false,
                    error: resolveHttpErrorMessage(
                        err,
                        options.schema.value,
                        options.pluginTranslator,
                        'errors.generic',
                    ),
                }
            }
            return
        }

        managedModal.value = {
            action,
            scope,
            ...(row !== undefined ? { row } : {}),
            component: action.modal.component,
            presentation,
            drawerWidth,
            props: baseProps,
            isLoading: false,
            error: null,
        }
    }

    function closeManagedModal(): void {
        managedModalSeq++
        managedModal.value = null
    }

    function buildActionInput(
        action: ActionSchema,
        isBulkEdit: boolean,
        values: Record<string, unknown>,
        checkedFields: Record<string, boolean>,
    ): Record<string, unknown> {
        return buildActionFieldInput(action.fields, isBulkEdit, values, checkedFields)
    }

    function buildDryRunPayload(
        action: ActionSchema,
        input: Record<string, unknown>,
    ): BulkActionDryRunPayload {
        return {
            scope: 'bulk',
            action: action.key,
            select_all_matching: selectAllMatching.value,
            keys: selectAllMatching.value ? [] : selectedKeys.value,
            excluded_keys: selectAllMatching.value ? excludedKeys.value : [],
            ...(selectAllMatching.value
                ? { query: toNonPaginatedQueryState(options.queryState.value) }
                : {}),
            ...(activeSelectionCohort.value !== null
                ? { cohort: activeSelectionCohort.value }
                : {}),
            input,
        }
    }

    function buildActionPayload(
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        input: Record<string, unknown>,
        row?: TableRow<TCells>,
        acceptDrift = false,
    ): ActionExecutionPayload {
        if (scope === 'table') {
            return {
                scope: 'table',
                action: action.key,
                input,
            }
        }
        if (scope === 'row' || scope === 'detail') {
            return {
                scope,
                action: action.key,
                row_key: row?._key ?? '',
                input,
            }
        }

        const activeDryRun = actionDryRun.value
        const impactToken =
            action.dry_run?.enabled === true &&
            activeDryRun?.status === 'ready' &&
            activeDryRun.result?.impact_token
                ? activeDryRun.result.impact_token
                : undefined

        return {
            scope: 'bulk',
            action: action.key,
            select_all_matching: selectAllMatching.value,
            keys: selectAllMatching.value ? [] : selectedKeys.value,
            excluded_keys: selectAllMatching.value ? excludedKeys.value : [],
            ...(impactToken !== undefined
                ? {
                      impact_token: impactToken,
                      ...(selectAllMatching.value
                          ? { query: toNonPaginatedQueryState(options.queryState.value) }
                          : {}),
                  }
                : selectAllMatching.value
                  ? {
                        expected_count:
                            acceptDrift && selectionDrift.value !== null
                                ? selectionDrift.value.actual_count
                                : selectedCount.value,
                        query: toNonPaginatedQueryState(options.queryState.value),
                    }
                  : {}),
            ...(activeSelectionCohort.value !== null
                ? { cohort: activeSelectionCohort.value }
                : {}),
            input,
        }
    }

    function normalizeActionErrors(
        rawErrors: Record<string, string[]>,
        isBulkEdit: boolean,
    ): Record<string, string[]> {
        return normalizeActionFieldErrors(rawErrors, isBulkEdit)
    }

    async function requestActionDryRun(): Promise<BulkActionDryRunResponse | null> {
        const dialog = pendingActionDialog.value
        if (!dialog || dialog.scope !== 'bulk' || dialog.action.dry_run?.enabled !== true) {
            return null
        }

        cancelInflightDryRun()
        const seq = ++dryRunSeq
        const currentStep = actionDryRun.value?.step ?? 'preview'
        const previewEndpoint = options.endpoints.value.action_preview

        if (!previewEndpoint) {
            actionDryRun.value = {
                step: currentStep,
                status: 'error',
                result: null,
                error: 'Action preview endpoint is not configured.',
            }
            return null
        }

        if (typeof options.transport.previewAction !== 'function') {
            actionDryRun.value = {
                step: currentStep,
                status: 'error',
                result: null,
                error: 'Table transport does not support action preview.',
            }
            return null
        }

        const controller = new AbortController()
        dryRunAbortController = controller

        const input = buildActionInput(
            dialog.action,
            dialog.isBulkEdit,
            actionModalValues.value,
            actionModalCheckedFields.value,
        )
        lastDryRunInputSnapshot = JSON.stringify(input)

        selectionDrift.value = null
        actionModalErrors.value = {}
        actionDryRun.value = {
            step: currentStep,
            status: 'loading',
            result: actionDryRun.value?.result ?? null,
            error: null,
        }

        try {
            const result = await options.transport.previewAction(
                previewEndpoint,
                buildDryRunPayload(dialog.action, input),
                { signal: controller.signal },
            )

            if (seq !== dryRunSeq || controller.signal.aborted) {
                return null
            }

            actionDryRun.value = {
                step: 'preview',
                status: 'ready',
                result,
                error: null,
            }
            return result
        } catch (err) {
            if (seq !== dryRunSeq || controller.signal.aborted || isAbortError(err)) {
                return null
            }

            if (err instanceof TableHttpError && err.status === 422) {
                const normalized = normalizeActionErrors(err.errors, dialog.isBulkEdit)
                if (Object.keys(normalized).length === 0 && err.message) {
                    normalized['_form'] = [err.message]
                }
                actionModalErrors.value = normalized
                actionDryRun.value = {
                    step: currentStep,
                    status: 'error',
                    result: actionDryRun.value?.result ?? null,
                    error: err.message,
                }
                return null
            }

            const errorObj = err instanceof Error ? err : new Error(String(err))
            actionDryRun.value = {
                step: currentStep,
                status: 'error',
                result: null,
                error: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                ),
            }
            options.onError?.(errorObj)
            return null
        } finally {
            if (dryRunAbortController === controller) {
                dryRunAbortController = null
            }
        }
    }

    function editActionDryRunInputs(): void {
        const dialog = pendingActionDialog.value
        if (!dialog || dialog.scope !== 'bulk' || dialog.action.dry_run?.enabled !== true) {
            return
        }
        cancelInflightDryRun()
        selectionDrift.value = null
        actionModalErrors.value = {}
        actionDryRun.value = {
            step: 'configure',
            status: 'stale',
            result: actionDryRun.value?.result ?? null,
            error: null,
        }
    }

    watch(
        [actionModalValues, actionModalCheckedFields],
        () => {
            const dialog = pendingActionDialog.value
            const dryRunCfg = dialog?.scope === 'bulk' ? dialog.action.dry_run : null
            if (!dialog || !dryRunCfg || dryRunCfg.enabled !== true) {
                return
            }

            const input = buildActionInput(
                dialog.action,
                dialog.isBulkEdit,
                actionModalValues.value,
                actionModalCheckedFields.value,
            )
            const snapshot = JSON.stringify(input)
            if (snapshot === lastDryRunInputSnapshot) {
                return
            }
            lastDryRunInputSnapshot = snapshot

            if (dryRunCfg.live_preview) {
                cancelInflightDryRun()
                if (actionDryRun.value !== null) {
                    actionDryRun.value = {
                        ...actionDryRun.value,
                        step: 'preview',
                        status: 'stale',
                        error: null,
                    }
                }
                const debounceMs = Math.max(0, dryRunCfg.live_preview_debounce_ms ?? 300)
                livePreviewDebounceTimer = setTimeout(() => {
                    livePreviewDebounceTimer = undefined
                    void requestActionDryRun()
                }, debounceMs)
                return
            }

            if (actionDryRun.value?.status === 'ready') {
                actionDryRun.value = {
                    ...actionDryRun.value,
                    status: 'stale',
                }
            }
        },
        { deep: true },
    )

    function closeActionDialog(): void {
        actionPropsSeq++
        cancelInflightDryRun()
        pendingActionDialog.value = null
        actionModalValues.value = {}
        actionModalCheckedFields.value = {}
        actionModalErrors.value = {}
        selectionDrift.value = null
        actionDryRun.value = null
        lastDryRunInputSnapshot = null
        isLoadingActionProps.value = false
    }

    async function runActionExecution(params: {
        actionKey: string
        scope?: 'table' | 'row' | 'detail' | 'bulk' | undefined
        payload: ActionExecutionPayload
        isBulkEdit: boolean
        contextRowKey?: string | undefined
        onBeforeSuccess?: (() => void) | undefined
        onConflict?: ((err: TableHttpError) => boolean | Promise<boolean>) | undefined
        onValidationError?:
            | ((normalizedErrors: Record<string, string[]>, rawError: TableHttpError) => void)
            | undefined
        onUnhandledError?: ((err: Error) => void) | undefined
    }): Promise<boolean> {
        const actionEndpoint = options.endpoints.value.action
        if (!actionEndpoint) {
            throw new Error('Table action endpoint is not configured.')
        }

        isSubmittingAction.value = true

        try {
            const response = await options.transport.executeAction(actionEndpoint, params.payload, {
                idempotencyKey: generateIdempotencyKey(),
            })

            params.onBeforeSuccess?.()

            if (isDownloadResponse(response)) {
                triggerBlobDownload(response.blob, response.filename ?? `${params.actionKey}.bin`)
                return true
            }

            if (isQueuedResponse(response)) {
                startBatchPolling(response)
                return true
            }

            await handleActionResult(response, params.contextRowKey, params.scope)
            return true
        } catch (err) {
            if (err instanceof TableHttpError) {
                if ((await params.onConflict?.(err)) === true) {
                    return false
                }
                if (err.status === 422) {
                    const normalized = normalizeActionErrors(err.errors, params.isBulkEdit)
                    if (Object.keys(normalized).length === 0 && err.message) {
                        normalized['_form'] = [err.message]
                    }
                    params.onValidationError?.(normalized, err)
                    return false
                }
            }

            const errorObj = err instanceof Error ? err : new Error(String(err))
            params.onUnhandledError?.(errorObj)
            options.onError?.(errorObj)
            return false
        } finally {
            isSubmittingAction.value = false
        }
    }

    async function executeServerAction(
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        input: Record<string, unknown>,
        isBulkEdit: boolean,
        row?: TableRow<TCells>,
        acceptDrift = false,
        fromDialog = false,
    ): Promise<void> {
        const payload = buildActionPayload(action, scope, input, row, acceptDrift)
        actionModalErrors.value = {}

        await runActionExecution({
            actionKey: action.key,
            scope,
            payload,
            isBulkEdit,
            contextRowKey: row?._key,
            onBeforeSuccess: () => {
                if (fromDialog) {
                    closeActionDialog()
                } else {
                    selectionDrift.value = null
                }
            },
            onConflict: async (err) => {
                if (err.isApprovalStateConflict) {
                    if (fromDialog || pendingActionDialog.value !== null) {
                        closeActionDialog()
                    }
                    const freshRow = err.payload?.row
                    if (freshRow) {
                        options.connection.patchRow(freshRow._key, freshRow as TableRow<TCells>)
                    } else {
                        await options.connection.refresh({ forceWriteConnection: true })
                    }
                    if (scope === 'detail') {
                        const targetKey = freshRow?._key ?? row?._key
                        if (targetKey) {
                            await options.onRefreshDetail?.(targetKey)
                        }
                    }
                    pushActionToast(err.message, 'warning')
                    return true
                }
                if (!err.isSelectionDrift) {
                    return false
                }
                const driftCode: SelectionDriftConflict['code'] =
                    err.code === 'preview_expired' || err.code === 'preview_stale'
                        ? err.code
                        : 'selection_drift'
                const rawDriftReason = err.payload?.drift_reason
                let typedDriftReason: SelectionDriftConflict['drift_reason']
                if (rawDriftReason === 'count_changed') {
                    typedDriftReason = 'count_changed'
                } else if (rawDriftReason === 'state_changed') {
                    typedDriftReason = 'state_changed'
                } else if (rawDriftReason === 'selection_changed') {
                    typedDriftReason = 'selection_changed'
                } else if (rawDriftReason === 'preview_expired') {
                    typedDriftReason = 'preview_expired'
                } else if (rawDriftReason === 'input_changed') {
                    typedDriftReason = 'input_changed'
                }
                const drift: SelectionDriftConflict = {
                    message: err.message,
                    code: driftCode,
                    expected_count: err.payload?.expected_count ?? selectedCount.value,
                    actual_count: err.payload?.actual_count ?? 0,
                    ...(typedDriftReason !== undefined ? { drift_reason: typedDriftReason } : {}),
                    ...(err.payload?.preview_required !== undefined
                        ? { preview_required: err.payload.preview_required }
                        : {}),
                }
                selectionDrift.value = drift
                if (actionDryRun.value !== null) {
                    actionDryRun.value = {
                        ...actionDryRun.value,
                        status: 'stale',
                    }
                } else if (
                    scope === 'bulk' &&
                    (action.dry_run?.enabled === true || err.payload?.preview_required === true)
                ) {
                    actionDryRun.value = {
                        step: 'preview',
                        status: 'stale',
                        result: null,
                        error: null,
                    }
                }
                if (!pendingActionDialog.value) {
                    pendingActionDialog.value = {
                        action,
                        scope,
                        ...(row !== undefined ? { row } : {}),
                        isBulkEdit,
                    }
                }
                return true
            },
            onValidationError: (normalized, err) => {
                actionModalErrors.value = normalized
                if (!fromDialog && pendingActionDialog.value === null) {
                    pushActionToast(err.message, 'error')
                    options.onError?.(err)
                }
            },
            onUnhandledError: (errorObj) => {
                const msg = resolveHttpErrorMessage(
                    errorObj,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                )
                if (fromDialog || pendingActionDialog.value !== null) {
                    actionModalErrors.value = { _form: [msg] }
                } else {
                    pushActionToast(msg, 'error')
                }
            },
        })
    }

    async function executeConfirmedAiAction(opts: {
        payload: ActionExecutionPayload
        isBulkEdit: boolean
        actionKey: string
        contextRowKey?: string | undefined
        onSuccess: () => void
        onAiConflict: (err: TableHttpError) => void
        onAiValidationError: (errors: Record<string, string[]>, rawError: TableHttpError) => void
        onUnhandledError: (err: Error) => void
    }): Promise<boolean> {
        return await runActionExecution({
            actionKey: opts.actionKey,
            payload: opts.payload,
            isBulkEdit: opts.isBulkEdit,
            contextRowKey: opts.contextRowKey,
            onBeforeSuccess: opts.onSuccess,
            onConflict: (err) => {
                if (
                    err.isSelectionDrift ||
                    err.isAiActionExpired ||
                    err.isPreviewStale ||
                    err.isRowLocked
                ) {
                    opts.onAiConflict(err)
                    return true
                }
                return false
            },
            onValidationError: opts.onAiValidationError,
            onUnhandledError: opts.onUnhandledError,
        })
    }

    async function openActionDialog(
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
    ): Promise<void> {
        cancelInflightDryRun()
        const bulkEdit = isBulkEditAction(action)
        pendingActionDialog.value = {
            action,
            scope,
            ...(row !== undefined ? { row } : {}),
            isBulkEdit: bulkEdit,
        }
        actionModalValues.value = buildInitialFieldValues(action.fields)
        const checked: Record<string, boolean> = {}
        if (bulkEdit) {
            for (const field of action.fields) {
                checked[field.name] = false
            }
        }
        actionModalCheckedFields.value = checked
        actionModalErrors.value = {}
        selectionDrift.value = null

        if (scope === 'bulk' && action.dry_run?.enabled === true) {
            const dryRunCfg = action.dry_run
            lastDryRunInputSnapshot = JSON.stringify(
                buildActionInput(
                    action,
                    bulkEdit,
                    actionModalValues.value,
                    actionModalCheckedFields.value,
                ),
            )
            const shouldAutoPreview =
                dryRunCfg.auto_preview === true ||
                (action.fields.length === 0 && dryRunCfg.auto_preview !== false)
            const initialStep: ActionDryRunState['step'] =
                dryRunCfg.live_preview || shouldAutoPreview || action.fields.length === 0
                    ? 'preview'
                    : 'configure'

            actionDryRun.value = {
                step: initialStep,
                status: 'idle',
                result: null,
                error: null,
            }

            if (shouldAutoPreview) {
                void requestActionDryRun()
            }
        } else {
            actionDryRun.value = null
            lastDryRunInputSnapshot = null
        }

        const modalEndpoint = options.endpoints.value.action_modal
        if (
            (scope === 'row' || scope === 'detail') &&
            action.type === 'function' &&
            action.fields.length > 0 &&
            row !== undefined &&
            modalEndpoint
        ) {
            const seq = ++actionPropsSeq
            isLoadingActionProps.value = true
            try {
                const url = buildActionModalUrl(modalEndpoint, action.key, row._key)
                const modalProps = await options.transport.fetchActionModalProps(url)
                if (seq !== actionPropsSeq || !pendingActionDialog.value) {
                    return
                }
                const values = modalProps['values']
                if (values !== null && typeof values === 'object' && !Array.isArray(values)) {
                    actionModalValues.value = {
                        ...actionModalValues.value,
                        ...(values as Record<string, unknown>),
                    }
                }
            } catch {
                // Fall back to field defaults if prefill fails.
            } finally {
                if (seq === actionPropsSeq) {
                    isLoadingActionProps.value = false
                }
            }
        }
    }

    async function triggerAction(
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
    ): Promise<void> {
        if (action.type === 'group') {
            return
        }

        if (scope === 'bulk' && !canRunBulkAction(action)) {
            return
        }

        if (
            (scope === 'row' || scope === 'detail') &&
            resolveRowActionDisabledReason(action, row) !== null
        ) {
            return
        }

        if (action.type === 'modal') {
            await openModalAction(action, scope, row)
            return
        }

        if (
            action.confirm !== null ||
            action.fields.length > 0 ||
            (scope === 'bulk' && action.dry_run?.enabled === true)
        ) {
            await openActionDialog(action, scope, row)
            return
        }

        if (action.type === 'frontend') {
            await dispatchFrontendAction(action, scope, row)
            return
        }

        if (action.type === 'route') {
            await dispatchRouteAction(action, row)
            return
        }

        await executeServerAction(action, scope, {}, false, row, false, false)
    }

    async function validateActionFieldWithPrecognition(opts: {
        fieldName: string
        isBulkEdit: boolean
        payload: ActionExecutionPayload
        currentErrors: Record<string, string[]>
        onUpdateErrors: (nextErrors: Record<string, string[]>) => void
    }): Promise<boolean> {
        const actionEndpoint = options.endpoints.value.action
        if (!options.precognitionEnabled.value || !actionEndpoint) {
            return true
        }

        const validateOnlyKey = opts.isBulkEdit
            ? `input.fields.${opts.fieldName}`
            : `input.${opts.fieldName}`

        try {
            await options.transport.executeAction(actionEndpoint, opts.payload, {
                precognition: { validateOnly: [validateOnlyKey] },
            })
            if (opts.fieldName in opts.currentErrors) {
                const next = { ...opts.currentErrors }
                delete next[opts.fieldName]
                opts.onUpdateErrors(next)
            }
            return true
        } catch (err) {
            if (err instanceof TableHttpError && err.status === 422) {
                const normalized = normalizeActionErrors(err.errors, opts.isBulkEdit)
                const fieldErr = normalized[opts.fieldName]
                if (fieldErr) {
                    opts.onUpdateErrors({
                        ...opts.currentErrors,
                        [opts.fieldName]: fieldErr,
                    })
                }
                return false
            }
            return false
        }
    }

    async function validateActionField(fieldName: string): Promise<boolean> {
        const dialog = pendingActionDialog.value
        if (!options.precognitionEnabled.value || !dialog) {
            return true
        }
        if (dialog.action.type !== 'function' && dialog.action.type !== 'download') {
            return true
        }

        const previewEndpoint = options.endpoints.value.action_preview
        const actionEndpoint = options.endpoints.value.action
        const useDryRunPreview =
            dialog.scope === 'bulk' &&
            dialog.action.dry_run?.enabled === true &&
            Boolean(previewEndpoint) &&
            typeof options.transport.previewAction === 'function'

        if (!useDryRunPreview && !actionEndpoint) {
            return true
        }

        const input = buildActionInput(
            dialog.action,
            dialog.isBulkEdit,
            actionModalValues.value,
            actionModalCheckedFields.value,
        )
        if (useDryRunPreview && previewEndpoint && options.transport.previewAction) {
            const validateOnlyKey = dialog.isBulkEdit
                ? `input.fields.${fieldName}`
                : `input.${fieldName}`
            try {
                await options.transport.previewAction(
                    previewEndpoint,
                    buildDryRunPayload(dialog.action, input),
                    { precognition: { validateOnly: [validateOnlyKey] } },
                )
                if (fieldName in actionModalErrors.value) {
                    const next = { ...actionModalErrors.value }
                    delete next[fieldName]
                    actionModalErrors.value = next
                }
                return true
            } catch (err) {
                if (err instanceof TableHttpError && err.status === 422) {
                    const normalized = normalizeActionErrors(err.errors, dialog.isBulkEdit)
                    const fieldErr = normalized[fieldName]
                    if (fieldErr) {
                        actionModalErrors.value = {
                            ...actionModalErrors.value,
                            [fieldName]: fieldErr,
                        }
                    }
                    return false
                }
                return false
            }
        }

        const payload = buildActionPayload(dialog.action, dialog.scope, input, dialog.row)

        return await validateActionFieldWithPrecognition({
            fieldName,
            isBulkEdit: dialog.isBulkEdit,
            payload,
            currentErrors: actionModalErrors.value,
            onUpdateErrors: (next) => {
                actionModalErrors.value = next
            },
        })
    }

    async function submitActionDialog(acceptDrift = false): Promise<void> {
        const dialog = pendingActionDialog.value
        if (!dialog || isSubmittingAction.value) {
            return
        }

        if (dialog.scope === 'bulk' && dialog.action.dry_run?.enabled === true) {
            const dryRun = actionDryRun.value
            if (dryRun === null || dryRun.step === 'configure') {
                await requestActionDryRun()
                return
            }
            if (
                selectionDrift.value !== null ||
                dryRun.status !== 'ready' ||
                dryRun.result === null ||
                !dryRun.result.can_execute ||
                dryRun.result.eligible_count <= 0
            ) {
                return
            }
        }

        const input = buildActionInput(
            dialog.action,
            dialog.isBulkEdit,
            actionModalValues.value,
            actionModalCheckedFields.value,
        )

        if (dialog.action.type === 'frontend') {
            closeActionDialog()
            await dispatchFrontendAction(dialog.action, dialog.scope, dialog.row, input)
            return
        }

        if (dialog.action.type === 'route') {
            const routeAction = dialog.action
            closeActionDialog()
            await dispatchRouteAction(routeAction, dialog.row, input)
            return
        }

        await executeServerAction(
            dialog.action,
            dialog.scope,
            input,
            dialog.isBulkEdit,
            dialog.row,
            acceptDrift,
            true,
        )
    }

    watch(
        () => options.schema.value.quick_create,
        (nextQc) => {
            quickCreateValues.value = buildInitialFieldValues(nextQc?.fields ?? [])
            quickCreateErrors.value = {}
            options.onQuickCreateReset?.()
        },
    )

    function applyQuickCreatePrefill(
        values: Record<string, unknown>,
        errors: Record<string, string[]>,
    ): void {
        const fields = options.schema.value.quick_create?.fields ?? []
        const nextValues: Record<string, unknown> = { ...quickCreateValues.value }
        const fieldNames = new Set<string>()
        for (const field of fields) {
            fieldNames.add(field.name)
            if (
                field.name !== '__proto__' &&
                field.name !== 'constructor' &&
                field.name !== 'prototype' &&
                Object.hasOwn(values, field.name) &&
                values[field.name] !== undefined
            ) {
                nextValues[field.name] = values[field.name]
            }
        }
        quickCreateValues.value = nextValues

        const nextErrors: Record<string, string[]> = {}
        for (const [key, msgs] of Object.entries(errors)) {
            if (
                key !== '__proto__' &&
                key !== 'constructor' &&
                key !== 'prototype' &&
                (key === '_form' || fieldNames.has(key)) &&
                Array.isArray(msgs) &&
                msgs.length > 0
            ) {
                nextErrors[key] = [...msgs]
            }
        }
        quickCreateErrors.value = nextErrors
    }

    function resetQuickCreate(resetOptions?: { restorePrefill?: boolean | undefined }): void {
        const fields = options.schema.value.quick_create?.fields ?? []
        quickCreateValues.value = resetOptions?.restorePrefill
            ? buildQuickCreateFieldValues(fields, options.initialQuickCreateValues)
            : buildInitialFieldValues(fields)
        quickCreateErrors.value = {}
        options.onQuickCreateReset?.()
    }

    function buildVisibleQuickCreateValues(): Record<string, unknown> {
        const qc = options.schema.value.quick_create
        if (!qc) {
            return {}
        }
        const values: Record<string, unknown> = {}
        for (const field of qc.fields) {
            if (isActionFieldVisible(field, quickCreateValues.value)) {
                values[field.name] = quickCreateValues.value[field.name]
            }
        }
        return values
    }

    async function validateQuickCreateField(fieldName: string): Promise<boolean> {
        const setEndpoint = options.endpoints.value.set
        if (!options.precognitionEnabled.value || !setEndpoint) {
            return true
        }

        try {
            await options.transport.mutateSet(
                setEndpoint,
                {
                    operation: 'create_row',
                    values: buildVisibleQuickCreateValues(),
                },
                {
                    precognition: { validateOnly: [`values.${fieldName}`] },
                },
            )
            if (fieldName in quickCreateErrors.value) {
                const next = { ...quickCreateErrors.value }
                delete next[fieldName]
                quickCreateErrors.value = next
            }
            return true
        } catch (err) {
            if (err instanceof TableHttpError && err.status === 422) {
                const normalized: Record<string, string[]> = { ...quickCreateErrors.value }
                for (const [k, msgs] of Object.entries(err.errors)) {
                    const clean = stripErrorKeyPrefix(k, ['values.'])
                    normalized[clean] = msgs
                }
                quickCreateErrors.value = normalized
                return false
            }
            return false
        }
    }

    async function submitQuickCreate(): Promise<boolean> {
        const qc = options.schema.value.quick_create
        const setEndpoint = options.endpoints.value.set
        if (!qc || !setEndpoint || isCreatingRow.value) {
            return false
        }

        isCreatingRow.value = true
        quickCreateErrors.value = {}

        try {
            const res = await options.transport.mutateSet<CreateRowResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'create_row',
                    values: buildVisibleQuickCreateValues(),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (res.refresh === 'row' && res.row && options.connection.insertRow) {
                options.connection.insertRow(
                    res.row,
                    qc.position === 'top' ? 'top' : 'bottom',
                )
            } else {
                await options.connection.refresh({ forceWriteConnection: true })
            }

            resetQuickCreate()

            if (res.message) {
                options.onActionResult?.({
                    ok: true,
                    status: 'success',
                    message: res.message,
                    refresh: res.refresh,
                    clear_selection: false,
                    redirect: null,
                    download: null,
                    undo: null,
                    row: res.row,
                    meta: {},
                })
            }

            return true
        } catch (err) {
            if (err instanceof TableHttpError && err.status === 422) {
                const normalized: Record<string, string[]> = {}
                for (const [k, msgs] of Object.entries(err.errors)) {
                    const clean = stripErrorKeyPrefix(k, ['values.'])
                    normalized[clean] = msgs
                }
                quickCreateErrors.value = normalized
                return false
            }

            quickCreateErrors.value = {
                _form: [
                    resolveHttpErrorMessage(
                        err,
                        options.schema.value,
                        options.pluginTranslator,
                        'errors.generic',
                    ),
                ],
            }
            return false
        } finally {
            isCreatingRow.value = false
        }
    }

    return {
        selectedKeys,
        selectedCount,
        selectedRowsOnPage,
        selectedRowCache: selectedRowCache as Readonly<Ref<Record<string, TableRow<TCells>>>>,
        selectAllMatching: selectAllMatching as Readonly<Ref<boolean>>,
        excludedKeys,
        activeSelectionCohort,
        selectedTotals,
        isLoadingSelectionSummary: computed(() => isLoadingSelectionSummary.value),
        isRowSelected,
        isRowSelectable,
        getRowDisabledReason,
        toggleRowSelection,
        setRowsSelection,
        isAllOnPageSelected,
        isSomeOnPageSelected,
        toggleSelectAllOnPage,
        enableSelectAllMatching,
        clearSelection,
        applySelectionPatch,
        canRunBulkAction,
        getBulkActionDisabledReason,
        triggerAction,
        pendingActionDialog: pendingActionDialog as Readonly<
            Ref<PendingActionDialogState<TCells> | null>
        >,
        actionModalValues,
        actionModalCheckedFields,
        actionModalErrors: actionModalErrors as Readonly<Ref<Record<string, string[]>>>,
        isSubmittingAction: computed(() => isSubmittingAction.value),
        isLoadingActionProps: computed(() => isLoadingActionProps.value),
        selectionDrift: selectionDrift as Readonly<Ref<SelectionDriftConflict | null>>,
        actionDryRun: actionDryRun as Readonly<Ref<ActionDryRunState | null>>,
        requestActionDryRun,
        editActionDryRunInputs,
        submitActionDialog,
        validateActionField,
        validateActionFieldWithPrecognition,
        executeConfirmedAiAction,
        closeActionDialog,
        managedModal: managedModal as Readonly<Ref<ManagedModalState<TCells> | null>>,
        closeManagedModal,
        bulkActionBatch: bulkActionBatch as Readonly<Ref<BulkActionBatchStatus | null>>,
        dismissBulkActionBatch,
        lastBulkPartialFailures: lastBulkPartialFailures as Readonly<
            Ref<ActionPartialFailureMeta | null>
        >,
        dismissBulkPartialFailures,
        undoToasts: undoToasts as Readonly<Ref<readonly UndoToastItem[]>>,
        registerUndoToast,
        executeUndo,
        dismissUndo,
        actionToasts: actionToasts as Readonly<Ref<readonly ActionToastItem[]>>,
        pushActionToast,
        dismissActionToast,
        quickCreateValues,
        quickCreateErrors: quickCreateErrors as Readonly<Ref<Record<string, string[]>>>,
        isCreatingRow: computed(() => isCreatingRow.value),
        validateQuickCreateField,
        submitQuickCreate,
        applyQuickCreatePrefill,
        resetQuickCreate,
        compareModalRows: compareModalRows as Readonly<Ref<readonly TableRow<TCells>[] | null>>,
        compareModalOptions: compareModalOptions as Readonly<Ref<CompareModalOpenOptions | null>>,
        openCompareModal,
        closeCompareModal,
        merge,
        mergeModal: merge.modalState,
        mergeModalState: merge.modalState,
        openMergeModal,
        closeMergeModal,
    }
}

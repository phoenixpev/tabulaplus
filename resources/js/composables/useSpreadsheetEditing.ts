import {
    computed,
    onScopeDispose,
    shallowRef,
    watch,
    type ComputedRef,
    type Ref,
} from 'vue'
import { translate } from '../formatters'
import type {
    ActionToastTone,
    DirtyCellChange,
    GridCellCoord,
    NormalizedGridCellRange,
    PendingLargePasteState,
    SkippedCellReason,
    SpreadsheetBatchSummary,
    StageCellChangeOptions,
    TabulaFormatters,
    TabulaTranslator,
    UseGridRangeSelectionReturn,
    UseSpreadsheetEditingReturn,
} from '../types/components'
import type { ColumnSchema, TableSchema } from '../types/schema'
import type { KeydownDelegateOptions } from '../types/transport'
import type { TableRow } from '../types/wire'
import { copyTextToClipboard } from '../utils/clipboard'
import {
    coerceCellInput,
    createEmptySkippedCounts,
    detectFillSeries,
    gridCellCoordKey,
    isCellEditableForRow,
    serializeRangeToTsv,
    streamTsvClipboard,
} from '../utils/spreadsheet'

const DEFAULT_MAX_CHANGES_PER_BATCH = 200
const DEFAULT_LARGE_PASTE_CONFIRM_THRESHOLD = 25

const SKIP_REASON_LABELS: Record<SkippedCellReason, string> = {
    locked: 'locked',
    masked: 'masked',
    unauthorized: 'unauthorized',
    non_editable: 'read-only',
    invalid_coercion: 'invalid',
    out_of_bounds: 'out of range',
}

export interface SpreadsheetMutationEntry {
    rowKey: string
    colKey: string
    value: unknown
    interaction?: string | undefined
    payload?: Record<string, unknown> | undefined
}

interface UndoSnapshotEntry {
    rowKey: string
    colKey: string
    previous: DirtyCellChange | null
}

interface UndoSnapshot {
    label: string
    entries: readonly UndoSnapshotEntry[]
}

interface PendingPasteBuffer {
    entries: readonly SpreadsheetMutationEntry[]
    preSkipped: Record<SkippedCellReason, number>
}

export interface UseSpreadsheetEditingOptions {
    schema: ComputedRef<TableSchema>
    rows: ComputedRef<readonly TableRow[]>
    columns: ComputedRef<readonly ColumnSchema[]>
    rangeSelection: UseGridRangeSelectionReturn
    dirtyCells: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>
    lockedByOtherKeys?: ComputedRef<ReadonlySet<string>> | Readonly<Ref<ReadonlySet<string>>> | undefined
    toggleBatchEditMode: (enabled?: boolean) => void
    stageCellChange: (
        rowKey: string,
        columnKey: string,
        value: unknown,
        options?: StageCellChangeOptions,
    ) => void
    revertCellChange: (rowKey: string, columnKey: string) => void
    formatters?: TabulaFormatters | undefined
    pluginTranslator?: TabulaTranslator | undefined
    largePasteConfirmThreshold?: number | undefined
    onNotify?: ((message: string, tone: ActionToastTone) => void) | undefined
    registerKeydownDelegate?:
        | ((
              delegate: (event: KeyboardEvent) => boolean | void,
              options?: KeydownDelegateOptions,
          ) => () => void)
        | undefined
    isOverlayActive?: (() => boolean) | undefined
}

export interface UseSpreadsheetEditingExtendedReturn extends UseSpreadsheetEditingReturn {
    statusMessage: Readonly<Ref<string>>
    lastError: Readonly<Ref<string | null>>
    fillDownActiveRange: () => SpreadsheetBatchSummary | null
    fillRightActiveRange: () => SpreadsheetBatchSummary | null
}

function isTypingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false
    }
    return (
        target.tagName === 'INPUT' ||
        target.tagName === 'TEXTAREA' ||
        target.tagName === 'SELECT' ||
        target.isContentEditable
    )
}

function sumSkipped(counts: Record<SkippedCellReason, number>): number {
    return (
        counts.locked +
        counts.masked +
        counts.unauthorized +
        counts.non_editable +
        counts.invalid_coercion +
        counts.out_of_bounds
    )
}

function formatSkipBreakdown(counts: Record<SkippedCellReason, number>): string {
    const parts: string[] = []
    for (const reason of Object.keys(SKIP_REASON_LABELS) as SkippedCellReason[]) {
        const count = counts[reason]
        if (count > 0) {
            parts.push(`${count} ${SKIP_REASON_LABELS[reason]}`)
        }
    }
    return parts.join(', ')
}

function cloneDirtyEntry(entry: DirtyCellChange): DirtyCellChange {
    return {
        ...entry,
        payload: { ...entry.payload },
    }
}

/**
 * Coordinates spreadsheet copy/paste, drag fill-handle series staging, batch-cap
 * enforcement, large-paste confirmation, and single-step undo exclusively through
 * `useBatchCellEditing.stageCellChange()` / `revertCellChange()` (never mutating `row.cells`).
 */
export function useSpreadsheetEditing(
    options: UseSpreadsheetEditingOptions,
): UseSpreadsheetEditingExtendedReturn {
    const fillPreviewRange = shallowRef<NormalizedGridCellRange | null>(null)
    const isDraggingFill = shallowRef(false)
    const pendingLargePaste = shallowRef<PendingLargePasteState | null>(null)
    const undoSnapshot = shallowRef<UndoSnapshot | null>(null)
    const statusMessage = shallowRef('')
    const lastError = shallowRef<string | null>(null)

    const canUndoSpreadsheet = computed(() => undoSnapshot.value !== null)
    const largePasteThreshold =
        options.largePasteConfirmThreshold ?? DEFAULT_LARGE_PASTE_CONFIRM_THRESHOLD

    let fillSourceRange: NormalizedGridCellRange | null = null
    let fillListenersAttached = false
    let pendingPasteBuffer: PendingPasteBuffer | null = null
    let isApplyingUndo = false

    watch(
        () => options.dirtyCells.value.size,
        (nextSize) => {
            if (nextSize === 0 && !isApplyingUndo) {
                undoSnapshot.value = null
            }
        },
    )

    watch(
        [options.rows, options.schema],
        () => {
            if (pendingLargePaste.value !== null || pendingPasteBuffer !== null) {
                cancelPendingPaste()
            }
        },
    )

    function getMaxChangesPerBatch(): number {
        const configured = options.schema.value.batch_editing?.max_changes_per_batch
        if (typeof configured === 'number' && Number.isFinite(configured) && configured > 0) {
            return Math.trunc(configured)
        }
        return DEFAULT_MAX_CHANGES_PER_BATCH
    }

    function getLockedKeys(): ReadonlySet<string> | undefined {
        return options.lockedByOtherKeys?.value
    }

    function buildRowMap(): Map<string, TableRow> {
        const map = new Map<string, TableRow>()
        for (const row of options.rows.value) {
            map.set(row._key, row)
        }
        return map
    }

    function buildColMap(): Map<string, ColumnSchema> {
        const map = new Map<string, ColumnSchema>()
        for (const col of options.columns.value) {
            map.set(col.key, col)
        }
        return map
    }

    function announceStatus(message: string, tone: ActionToastTone): void {
        statusMessage.value = message
        lastError.value = tone === 'error' ? message : null
        options.onNotify?.(message, tone)
    }

    function buildBatchLimitMessage(requested: number, max: number): string {
        return translate(
            options.schema.value,
            options.pluginTranslator,
            'spreadsheet.batch_limit_exceeded',
            { requested, max },
        )
    }

    function buildSummaryMessage(summary: SpreadsheetBatchSummary): string {
        if (summary.skippedCount === 0) {
            return translate(
                options.schema.value,
                options.pluginTranslator,
                'spreadsheet.staged_summary',
                { staged: summary.stagedCount },
            )
        }
        const base = translate(
            options.schema.value,
            options.pluginTranslator,
            'spreadsheet.staged_with_skipped',
            { staged: summary.stagedCount, skipped: summary.skippedCount },
        )
        const breakdown = formatSkipBreakdown(summary.skippedByReason)
        return breakdown !== '' ? `${base} — ${breakdown}` : base
    }

    function evaluateMutations(
        entries: readonly SpreadsheetMutationEntry[],
        preSkipped?: Record<SkippedCellReason, number>,
    ): {
        valid: Array<{
            rowKey: string
            colKey: string
            value: unknown
            interaction: 'update' | 'toggle'
            payload: Record<string, unknown>
            version: string | null
        }>
        skippedByReason: Record<SkippedCellReason, number>
        projectedSize: number
    } {
        const rowMap = buildRowMap()
        const colMap = buildColMap()
        const lockedKeys = getLockedKeys()
        const skippedByReason = preSkipped ? { ...preSkipped } : createEmptySkippedCounts()

        // Deduplicate by cell coordinate (last write wins within a single batch op).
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
        const projectedKeys = new Set(options.dirtyCells.value.keys())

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

            const existingDirty = options.dirtyCells.value.get(cellKey)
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

        return { valid, skippedByReason, projectedSize: projectedKeys.size }
    }

    function applyMutationsInternal(
        entries: readonly SpreadsheetMutationEntry[],
        label: string,
        preSkipped?: Record<SkippedCellReason, number>,
    ): SpreadsheetBatchSummary {
        const { valid, skippedByReason, projectedSize } = evaluateMutations(entries, preSkipped)
        const skippedCount = sumSkipped(skippedByReason)
        const maxChanges = getMaxChangesPerBatch()

        // Strict batch-cap refusal BEFORE toggling batch mode or staging any cell.
        if (projectedSize > maxChanges) {
            announceStatus(buildBatchLimitMessage(projectedSize, maxChanges), 'error')
            return { stagedCount: 0, skippedCount, skippedByReason }
        }

        if (valid.length === 0) {
            const summary: SpreadsheetBatchSummary = {
                stagedCount: 0,
                skippedCount,
                skippedByReason,
            }
            if (skippedCount > 0) {
                announceStatus(buildSummaryMessage(summary), 'warning')
            }
            return summary
        }

        const snapshotEntries: UndoSnapshotEntry[] = valid.map((item) => {
            const existing = options.dirtyCells.value.get(
                gridCellCoordKey(item.rowKey, item.colKey),
            )
            return {
                rowKey: item.rowKey,
                colKey: item.colKey,
                previous: existing ? cloneDirtyEntry(existing) : null,
            }
        })
        undoSnapshot.value = { label, entries: snapshotEntries }

        options.toggleBatchEditMode(true)
        for (const item of valid) {
            options.stageCellChange(item.rowKey, item.colKey, item.value, {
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
        announceStatus(buildSummaryMessage(summary), 'success')
        return summary
    }

    function stageSpreadsheetMutations(
        entries: readonly SpreadsheetMutationEntry[],
        label = 'edit',
    ): SpreadsheetBatchSummary {
        return applyMutationsInternal(entries, label)
    }

    function undoLastSpreadsheetOp(): boolean {
        const snapshot = undoSnapshot.value
        if (!snapshot) {
            return false
        }
        undoSnapshot.value = null
        isApplyingUndo = true

        try {
            if (snapshot.entries.some((entry) => entry.previous !== null)) {
                options.toggleBatchEditMode(true)
            }
            for (const entry of snapshot.entries) {
                if (entry.previous === null) {
                    options.revertCellChange(entry.rowKey, entry.colKey)
                } else {
                    options.stageCellChange(
                        entry.rowKey,
                        entry.colKey,
                        entry.previous.value,
                        {
                            interaction: entry.previous.interaction,
                            payload: { ...entry.previous.payload },
                            version: entry.previous.version,
                            originalValue: entry.previous.originalValue,
                            source: entry.previous.source,
                            rowLabel: entry.previous.rowLabel,
                            columnLabel: entry.previous.columnLabel,
                            currentDisplay: entry.previous.currentDisplay,
                            proposedDisplay: entry.previous.proposedDisplay,
                            requiresConfirm: entry.previous.requiresConfirm,
                        },
                    )
                }
            }
        } finally {
            isApplyingUndo = false
        }

        announceStatus(`Undid ${snapshot.label} (${snapshot.entries.length} cell(s)).`, 'info')
        return true
    }

    function handleCopyEvent(event: ClipboardEvent): boolean {
        const activeRange = options.rangeSelection.activeRange.value
        if (!activeRange || isTypingTarget(event.target)) {
            return false
        }

        if (typeof window !== 'undefined' && typeof window.getSelection === 'function') {
            const nativeSelection = window.getSelection()?.toString() ?? ''
            if (nativeSelection !== '') {
                return false
            }
        }

        const tsv = serializeRangeToTsv(
            options.rows.value,
            options.columns.value,
            activeRange,
            options.schema.value,
            options.dirtyCells.value,
            options.formatters,
        )

        if (event.clipboardData && typeof event.clipboardData.setData === 'function') {
            event.clipboardData.setData('text/plain', tsv)
            event.preventDefault()
        } else {
            event.preventDefault()
            void copyTextToClipboard(tsv)
        }
        return true
    }

    function handlePasteEvent(event: ClipboardEvent): boolean {
        const caps = options.schema.value.capabilities
        if (!caps.multi_cell_paste || !caps.batch_cell_editing) {
            return false
        }
        if (isTypingTarget(event.target)) {
            return false
        }

        const activeRange = options.rangeSelection.activeRange.value
        const anchor = activeRange
            ? { rowKey: activeRange.rowKeys[0]!, colKey: activeRange.colKeys[0]! }
            : options.rangeSelection.anchor.value
        if (!anchor) {
            return false
        }

        const rawText = event.clipboardData?.getData('text/plain') ?? ''
        if (rawText === '') {
            return false
        }

        const rows = options.rows.value
        const columns = options.columns.value
        const startRowIdx = rows.findIndex((row) => row._key === anchor.rowKey)
        const startColIdx = columns.findIndex((col) => col.key === anchor.colKey)
        if (startRowIdx < 0 || startColIdx < 0) {
            return false
        }

        const maxChanges = getMaxChangesPerBatch()
        const lockedKeys = getLockedKeys()
        const preSkipped = createEmptySkippedCounts()
        const entries: SpreadsheetMutationEntry[] = []
        const distinctRows = new Set<string>()
        const projectedKeys = new Set(options.dirtyCells.value.keys())

        const updateProjectedKey = (row: TableRow, colKey: string, value: unknown): void => {
            const cellKey = gridCellCoordKey(row._key, colKey)
            const existingDirty = options.dirtyCells.value.get(cellKey)
            const originalValue =
                existingDirty !== undefined && existingDirty.originalValue !== undefined
                    ? existingDirty.originalValue
                    : (row.cells[colKey] ?? null)
            if (Object.is(value, originalValue)) {
                projectedKeys.delete(cellKey)
            } else {
                projectedKeys.add(cellKey)
            }
        }

        let exceededBatchLimit = false
        let hasAnyRow = false
        let pendingSingleCell: string | null = null
        let isSingleCellBroadcast = false

        const processMultiPasteRow = (sourceLine: readonly string[], r: number): boolean => {
            const targetRow = rows[startRowIdx + r]
            for (let c = 0; c < sourceLine.length; c++) {
                const targetCol = columns[startColIdx + c]
                if (!targetRow || !targetCol) {
                    preSkipped.out_of_bounds++
                    continue
                }
                const editability = isCellEditableForRow(targetRow, targetCol, lockedKeys)
                if (!editability.editable) {
                    preSkipped[editability.reason]++
                    continue
                }
                const coerced = coerceCellInput(
                    sourceLine[c]!,
                    targetCol,
                    targetRow,
                    options.schema.value,
                )
                if (!coerced.ok) {
                    preSkipped[coerced.reason]++
                    continue
                }
                entries.push({
                    rowKey: targetRow._key,
                    colKey: targetCol.key,
                    value: coerced.value,
                    interaction: coerced.interaction,
                    payload: { value: coerced.value },
                })
                distinctRows.add(targetRow._key)
                updateProjectedKey(targetRow, targetCol.key, coerced.value)
                if (projectedKeys.size > maxChanges) {
                    exceededBatchLimit = true
                    return false
                }
            }
            return true
        }

        streamTsvClipboard(rawText, (sourceLine, r) => {
            hasAnyRow = true
            if (
                r === 0 &&
                sourceLine.length === 1 &&
                activeRange !== null &&
                activeRange.cellCount > 1
            ) {
                pendingSingleCell = sourceLine[0]!
                isSingleCellBroadcast = true
                return true
            }
            if (isSingleCellBroadcast && pendingSingleCell !== null) {
                isSingleCellBroadcast = false
                const deferred = pendingSingleCell
                pendingSingleCell = null
                if (!processMultiPasteRow([deferred], 0)) {
                    return false
                }
            }
            return processMultiPasteRow(sourceLine, r)
        })

        if (!hasAnyRow) {
            return false
        }

        if (isSingleCellBroadcast && pendingSingleCell !== null && activeRange !== null) {
            const singleRaw = pendingSingleCell
            const rowMap = buildRowMap()
            const colMap = buildColMap()
            outer: for (const rowKey of activeRange.rowKeys) {
                for (const colKey of activeRange.colKeys) {
                    const row = rowMap.get(rowKey)
                    const col = colMap.get(colKey)
                    if (!row || !col) {
                        preSkipped.out_of_bounds++
                        continue
                    }
                    const editability = isCellEditableForRow(row, col, lockedKeys)
                    if (!editability.editable) {
                        preSkipped[editability.reason]++
                        continue
                    }
                    const coerced = coerceCellInput(singleRaw, col, row, options.schema.value)
                    if (!coerced.ok) {
                        preSkipped[coerced.reason]++
                        continue
                    }
                    entries.push({
                        rowKey,
                        colKey,
                        value: coerced.value,
                        interaction: coerced.interaction,
                        payload: { value: coerced.value },
                    })
                    distinctRows.add(rowKey)
                    updateProjectedKey(row, colKey, coerced.value)
                    if (projectedKeys.size > maxChanges) {
                        exceededBatchLimit = true
                        break outer
                    }
                }
            }
        }

        event.preventDefault()

        // Enforce batch-cap refusal BEFORE asking for large-paste confirmation.
        if (exceededBatchLimit) {
            pendingPasteBuffer = null
            pendingLargePaste.value = null
            announceStatus(buildBatchLimitMessage(projectedKeys.size, maxChanges), 'error')
            return true
        }

        const { projectedSize } = evaluateMutations(entries, preSkipped)
        if (projectedSize > maxChanges) {
            pendingPasteBuffer = null
            pendingLargePaste.value = null
            announceStatus(buildBatchLimitMessage(projectedSize, maxChanges), 'error')
            return true
        }

        if (entries.length > largePasteThreshold) {
            const skippedCount = sumSkipped(preSkipped)
            pendingPasteBuffer = { entries, preSkipped }
            pendingLargePaste.value = {
                cellCount: entries.length,
                rowCount: distinctRows.size,
                skippedCount,
                skippedByReason: preSkipped,
            }
            const confirmMsg = translate(
                options.schema.value,
                options.pluginTranslator,
                'spreadsheet.large_paste_confirm',
                { count: entries.length, rows: distinctRows.size },
            )
            statusMessage.value = confirmMsg
            return true
        }

        pendingPasteBuffer = null
        pendingLargePaste.value = null
        applyMutationsInternal(entries, 'paste', preSkipped)
        return true
    }

    function confirmPendingPaste(): SpreadsheetBatchSummary | null {
        const buffer = pendingPasteBuffer
        pendingPasteBuffer = null
        pendingLargePaste.value = null
        if (!buffer) {
            return null
        }
        return applyMutationsInternal(buffer.entries, 'paste', buffer.preSkipped)
    }

    function cancelPendingPaste(): void {
        pendingPasteBuffer = null
        pendingLargePaste.value = null
    }

    function detachFillListeners(): void {
        if (fillListenersAttached && typeof window !== 'undefined') {
            window.removeEventListener('pointerup', finishFillDrag)
            window.removeEventListener('pointercancel', cancelFillDrag)
            fillListenersAttached = false
        }
    }

    function cancelFillDrag(): void {
        detachFillListeners()
        isDraggingFill.value = false
        fillSourceRange = null
        fillPreviewRange.value = null
    }

    function buildFillEntries(
        source: NormalizedGridCellRange,
        target: NormalizedGridCellRange,
    ): { entries: SpreadsheetMutationEntry[]; preSkipped: Record<SkippedCellReason, number> } {
        const rows = options.rows.value
        const columns = options.columns.value
        const lockedKeys = getLockedKeys()
        const entries: SpreadsheetMutationEntry[] = []
        const preSkipped = createEmptySkippedCounts()

        const extendsVertically =
            target.startRowIdx < source.startRowIdx || target.endRowIdx > source.endRowIdx
        const extendsHorizontally =
            target.startColIdx < source.startColIdx || target.endColIdx > source.endColIdx

        if (extendsVertically) {
            for (let c = source.startColIdx; c <= source.endColIdx; c++) {
                const col = columns[c]
                if (!col || col.component.name === 'tabula:masked-text') {
                    const skippedRows =
                        target.endRowIdx -
                        target.startRowIdx +
                        1 -
                        (source.endRowIdx - source.startRowIdx + 1)
                    if (col && skippedRows > 0) {
                        preSkipped.masked += skippedRows
                    }
                    continue
                }

                const seedValues: unknown[] = []
                for (let r = source.startRowIdx; r <= source.endRowIdx; r++) {
                    const row = rows[r]
                    if (!row) {
                        continue
                    }
                    const dirty = options.dirtyCells.value.get(gridCellCoordKey(row._key, col.key))
                    seedValues.push(dirty !== undefined ? dirty.value : (row.cells[col.key] ?? null))
                }
                const series = detectFillSeries(seedValues, col)

                // Fill downward
                for (let r = source.endRowIdx + 1; r <= target.endRowIdx; r++) {
                    const row = rows[r]
                    if (!row) {
                        preSkipped.out_of_bounds++
                        continue
                    }
                    const editability = isCellEditableForRow(row, col, lockedKeys)
                    if (!editability.editable) {
                        preSkipped[editability.reason]++
                        continue
                    }
                    const value = series.generate(r - source.endRowIdx)
                    entries.push({
                        rowKey: row._key,
                        colKey: col.key,
                        value,
                        interaction: editability.interaction,
                        payload: { value },
                    })
                }

                // Fill upward
                for (let r = source.startRowIdx - 1; r >= target.startRowIdx; r--) {
                    const row = rows[r]
                    if (!row) {
                        preSkipped.out_of_bounds++
                        continue
                    }
                    const editability = isCellEditableForRow(row, col, lockedKeys)
                    if (!editability.editable) {
                        preSkipped[editability.reason]++
                        continue
                    }
                    const value = series.generate(r - source.endRowIdx)
                    entries.push({
                        rowKey: row._key,
                        colKey: col.key,
                        value,
                        interaction: editability.interaction,
                        payload: { value },
                    })
                }
            }
        } else if (extendsHorizontally) {
            for (let r = source.startRowIdx; r <= source.endRowIdx; r++) {
                const row = rows[r]
                if (!row) {
                    continue
                }
                const seedValues: unknown[] = []
                let sourceCol: ColumnSchema | undefined
                let hasMaskedSource = false
                for (let c = source.startColIdx; c <= source.endColIdx; c++) {
                    const col = columns[c]
                    if (!col) {
                        continue
                    }
                    if (col.component.name === 'tabula:masked-text') {
                        hasMaskedSource = true
                        break
                    }
                    sourceCol ??= col
                    const dirty = options.dirtyCells.value.get(gridCellCoordKey(row._key, col.key))
                    seedValues.push(dirty !== undefined ? dirty.value : (row.cells[col.key] ?? null))
                }
                if (hasMaskedSource || !sourceCol) {
                    const skippedCols =
                        target.endColIdx -
                        target.startColIdx +
                        1 -
                        (source.endColIdx - source.startColIdx + 1)
                    if (hasMaskedSource && skippedCols > 0) {
                        preSkipped.masked += skippedCols
                    }
                    continue
                }

                const series = detectFillSeries(seedValues, sourceCol)
                const applyHorizontalTarget = (colIdx: number, offset: number): void => {
                    const targetCol = columns[colIdx]
                    if (!targetCol) {
                        preSkipped.out_of_bounds++
                        return
                    }
                    const editability = isCellEditableForRow(row, targetCol, lockedKeys)
                    if (!editability.editable) {
                        preSkipped[editability.reason]++
                        return
                    }
                    const rawFilled = series.generate(offset)
                    let finalValue = rawFilled
                    let finalInteraction = editability.interaction
                    if (targetCol.component.name !== sourceCol.component.name) {
                        const coerced = coerceCellInput(
                            rawFilled === null || rawFilled === undefined ? '' : String(rawFilled),
                            targetCol,
                            row,
                            options.schema.value,
                        )
                        if (!coerced.ok) {
                            preSkipped[coerced.reason]++
                            return
                        }
                        finalValue = coerced.value
                        finalInteraction = coerced.interaction
                    }
                    entries.push({
                        rowKey: row._key,
                        colKey: targetCol.key,
                        value: finalValue,
                        interaction: finalInteraction,
                        payload: { value: finalValue },
                    })
                }

                for (let c = source.endColIdx + 1; c <= target.endColIdx; c++) {
                    applyHorizontalTarget(c, c - source.endColIdx)
                }
                for (let c = source.startColIdx - 1; c >= target.startColIdx; c--) {
                    applyHorizontalTarget(c, c - source.endColIdx)
                }
            }
        }

        return { entries, preSkipped }
    }

    function finishFillDrag(): void {
        const source = fillSourceRange
        const target = fillPreviewRange.value
        cancelFillDrag()
        if (!source || !target) {
            return
        }
        if (
            source.startRowIdx === target.startRowIdx &&
            source.endRowIdx === target.endRowIdx &&
            source.startColIdx === target.startColIdx &&
            source.endColIdx === target.endColIdx
        ) {
            return
        }
        const { entries, preSkipped } = buildFillEntries(source, target)
        applyMutationsInternal(entries, 'fill', preSkipped)
    }

    function onFillHandlePointerDown(event: PointerEvent): void {
        const caps = options.schema.value.capabilities
        if (!caps.fill_handle || !caps.batch_cell_editing || event.button !== 0) {
            return
        }
        const activeRange = options.rangeSelection.activeRange.value
        if (!activeRange) {
            return
        }
        event.preventDefault()
        event.stopPropagation()

        fillSourceRange = activeRange
        fillPreviewRange.value = activeRange
        isDraggingFill.value = true

        if (typeof window !== 'undefined' && !fillListenersAttached) {
            window.addEventListener('pointerup', finishFillDrag)
            window.addEventListener('pointercancel', cancelFillDrag)
            fillListenersAttached = true
        }
    }

    function onCellFillHover(coord: GridCellCoord): void {
        if (!isDraggingFill.value || !fillSourceRange) {
            return
        }
        const rows = options.rows.value
        const columns = options.columns.value
        const hoverRowIdx = rows.findIndex((row) => row._key === coord.rowKey)
        const hoverColIdx = columns.findIndex((col) => col.key === coord.colKey)
        if (hoverRowIdx < 0 || hoverColIdx < 0) {
            return
        }

        const source = fillSourceRange
        const rowDist =
            hoverRowIdx > source.endRowIdx
                ? hoverRowIdx - source.endRowIdx
                : hoverRowIdx < source.startRowIdx
                  ? source.startRowIdx - hoverRowIdx
                  : 0
        const colDist =
            hoverColIdx > source.endColIdx
                ? hoverColIdx - source.endColIdx
                : hoverColIdx < source.startColIdx
                  ? source.startColIdx - hoverColIdx
                  : 0

        let startRowIdx = source.startRowIdx
        let endRowIdx = source.endRowIdx
        let startColIdx = source.startColIdx
        let endColIdx = source.endColIdx

        // Dominant axis lock (matches Excel/Sheets fill handle behavior).
        if (rowDist >= colDist && rowDist > 0) {
            startRowIdx = Math.min(source.startRowIdx, hoverRowIdx)
            endRowIdx = Math.max(source.endRowIdx, hoverRowIdx)
        } else if (colDist > 0) {
            startColIdx = Math.min(source.startColIdx, hoverColIdx)
            endColIdx = Math.max(source.endColIdx, hoverColIdx)
        }

        const rowSlice = rows.slice(startRowIdx, endRowIdx + 1).map((r) => r._key)
        const colSlice = columns.slice(startColIdx, endColIdx + 1).map((c) => c.key)
        fillPreviewRange.value = {
            startRowIdx,
            endRowIdx,
            startColIdx,
            endColIdx,
            rowKeys: rowSlice,
            colKeys: colSlice,
            cellCount: rowSlice.length * colSlice.length,
        }
    }

    function fillDownActiveRange(): SpreadsheetBatchSummary | null {
        const caps = options.schema.value.capabilities
        if (!caps.fill_handle || !caps.batch_cell_editing) {
            return null
        }
        const activeRange = options.rangeSelection.activeRange.value
        if (!activeRange) {
            return null
        }

        const isSingleRow = activeRange.startRowIdx === activeRange.endRowIdx
        if (isSingleRow && activeRange.startRowIdx <= 0) {
            return null
        }

        const sourceRowIdx = isSingleRow ? activeRange.startRowIdx - 1 : activeRange.startRowIdx
        const rows = options.rows.value
        const sourceRowKeys = rows.slice(sourceRowIdx, sourceRowIdx + 1).map((row) => row._key)
        const targetRowKeys = rows
            .slice(sourceRowIdx, activeRange.endRowIdx + 1)
            .map((row) => row._key)

        const source: NormalizedGridCellRange = {
            startRowIdx: sourceRowIdx,
            endRowIdx: sourceRowIdx,
            startColIdx: activeRange.startColIdx,
            endColIdx: activeRange.endColIdx,
            rowKeys: sourceRowKeys,
            colKeys: activeRange.colKeys,
            cellCount: sourceRowKeys.length * activeRange.colKeys.length,
        }
        const target: NormalizedGridCellRange = {
            startRowIdx: sourceRowIdx,
            endRowIdx: activeRange.endRowIdx,
            startColIdx: activeRange.startColIdx,
            endColIdx: activeRange.endColIdx,
            rowKeys: targetRowKeys,
            colKeys: activeRange.colKeys,
            cellCount: targetRowKeys.length * activeRange.colKeys.length,
        }

        const { entries, preSkipped } = buildFillEntries(source, target)
        return applyMutationsInternal(entries, 'fill down', preSkipped)
    }

    function fillRightActiveRange(): SpreadsheetBatchSummary | null {
        const caps = options.schema.value.capabilities
        if (!caps.fill_handle || !caps.batch_cell_editing) {
            return null
        }
        const activeRange = options.rangeSelection.activeRange.value
        if (!activeRange) {
            return null
        }

        const isSingleCol = activeRange.startColIdx === activeRange.endColIdx
        if (isSingleCol && activeRange.startColIdx <= 0) {
            return null
        }

        const sourceColIdx = isSingleCol ? activeRange.startColIdx - 1 : activeRange.startColIdx
        const columns = options.columns.value
        const sourceColKeys = columns.slice(sourceColIdx, sourceColIdx + 1).map((col) => col.key)
        const targetColKeys = columns
            .slice(sourceColIdx, activeRange.endColIdx + 1)
            .map((col) => col.key)

        const source: NormalizedGridCellRange = {
            startRowIdx: activeRange.startRowIdx,
            endRowIdx: activeRange.endRowIdx,
            startColIdx: sourceColIdx,
            endColIdx: sourceColIdx,
            rowKeys: activeRange.rowKeys,
            colKeys: sourceColKeys,
            cellCount: activeRange.rowKeys.length * sourceColKeys.length,
        }
        const target: NormalizedGridCellRange = {
            startRowIdx: activeRange.startRowIdx,
            endRowIdx: activeRange.endRowIdx,
            startColIdx: sourceColIdx,
            endColIdx: activeRange.endColIdx,
            rowKeys: activeRange.rowKeys,
            colKeys: targetColKeys,
            cellCount: activeRange.rowKeys.length * targetColKeys.length,
        }

        const { entries, preSkipped } = buildFillEntries(source, target)
        return applyMutationsInternal(entries, 'fill right', preSkipped)
    }

    const unregisterKeydown = options.registerKeydownDelegate?.(
        (event) => {
            if (options.isOverlayActive?.() || isTypingTarget(event.target)) {
                return
            }
            const isMod = event.ctrlKey || event.metaKey
            if (!isMod || event.shiftKey || event.altKey) {
                return
            }
            const key = event.key.toLowerCase()
            if (key === 'z') {
                if (canUndoSpreadsheet.value) {
                    event.preventDefault()
                    undoLastSpreadsheetOp()
                    return true
                }
                return
            }
            const caps = options.schema.value.capabilities
            if (
                caps.fill_handle &&
                caps.batch_cell_editing &&
                options.rangeSelection.activeRange.value !== null
            ) {
                if (key === 'd') {
                    event.preventDefault()
                    fillDownActiveRange()
                    return true
                }
                if (key === 'r') {
                    event.preventDefault()
                    fillRightActiveRange()
                    return true
                }
            }
            return
        },
        { priority: 50, allowWithoutKeyboardNav: true },
    )

    onScopeDispose(() => {
        detachFillListeners()
        pendingPasteBuffer = null
        unregisterKeydown?.()
    })

    return {
        fillPreviewRange: fillPreviewRange as Readonly<Ref<NormalizedGridCellRange | null>>,
        isDraggingFill: isDraggingFill as Readonly<Ref<boolean>>,
        pendingLargePaste: pendingLargePaste as Readonly<Ref<PendingLargePasteState | null>>,
        canUndoSpreadsheet,
        statusMessage: statusMessage as Readonly<Ref<string>>,
        lastError: lastError as Readonly<Ref<string | null>>,
        onFillHandlePointerDown,
        onCellFillHover,
        handleCopyEvent,
        handlePasteEvent,
        confirmPendingPaste,
        cancelPendingPaste,
        undoLastSpreadsheetOp,
        fillDownActiveRange,
        fillRightActiveRange,
        stageSpreadsheetMutations,
    }
}

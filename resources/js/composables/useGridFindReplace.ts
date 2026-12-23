import {
    computed,
    onScopeDispose,
    ref,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue'
import { translate } from '../formatters'
import type {
    ActionToastTone,
    DirtyCellChange,
    GridFindMatch,
    GridFindReplaceMode,
    GridFindScope,
    NormalizedGridCellRange,
    SkippedCellReason,
    SpreadsheetBatchSummary,
    TabulaFormatters,
    TabulaTranslator,
    UseGridFindReplaceReturn,
} from '../types/components'
import type { ColumnSchema, TableSchema } from '../types/schema'
import type { KeydownDelegateOptions } from '../types/transport'
import type { TableRow } from '../types/wire'
import {
    applyCellReplacement,
    coerceCellInput,
    createEmptySkippedCounts,
    findCellMatches,
    gridCellCoordKey,
    isCellEditableForRow,
    validateSafeRegex,
} from '../utils/spreadsheet'
import type { SpreadsheetMutationEntry } from './useSpreadsheetEditing'

const DEFAULT_FIND_DEBOUNCE_MS = 120
const DEFAULT_MAX_CHANGES_PER_BATCH = 200

export interface UseGridFindReplaceOptions {
    schema: ComputedRef<TableSchema>
    rows: ComputedRef<readonly TableRow[]>
    columns: ComputedRef<readonly ColumnSchema[]>
    dirtyCells: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>
    enabled?: MaybeRefOrGetter<boolean> | undefined
    debounceMs?: number | undefined
    activeRange?: ComputedRef<NormalizedGridCellRange | null> | undefined
    lockedByOtherKeys?: ComputedRef<ReadonlySet<string>> | Readonly<Ref<ReadonlySet<string>>> | undefined
    stageSpreadsheetMutations: (
        entries: readonly SpreadsheetMutationEntry[],
        label?: string,
    ) => SpreadsheetBatchSummary
    formatters?: TabulaFormatters | undefined
    pluginTranslator?: TabulaTranslator | undefined
    onNotify?: ((message: string, tone: ActionToastTone) => void) | undefined
    registerKeydownDelegate?:
        | ((
              delegate: (event: KeyboardEvent) => boolean | void,
              options?: KeydownDelegateOptions,
          ) => () => void)
        | undefined
    isOverlayActive?: (() => boolean) | undefined
}

export interface UseGridFindReplaceExtendedReturn extends UseGridFindReplaceReturn {
    loadedRowCount: ComputedRef<number>
    canReplace: ComputedRef<boolean>
    statusMessage: Readonly<Ref<string>>
    flushSearch: () => void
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

/**
 * Manages client-side Find & Replace over currently loaded rows with ReDoS-guarded
 * regex support, `tabula:masked-text` zero-leak exclusion, and exclusive batch staging.
 */
export function useGridFindReplace(
    options: UseGridFindReplaceOptions,
): UseGridFindReplaceExtendedReturn {
    const isOpen = shallowRef(false)
    const mode = shallowRef<GridFindReplaceMode>('find')
    const query = ref('')
    const debouncedQuery = shallowRef('')
    const replacement = ref('')
    const matchCase = ref(false)
    const wholeCell = ref(false)
    const useRegex = ref(false)
    const scope = ref<GridFindScope>('all_visible')
    const activeMatchIndex = shallowRef(-1)
    const statusMessage = shallowRef('')

    const debounceMs = Math.max(0, options.debounceMs ?? DEFAULT_FIND_DEBOUNCE_MS)
    let scanTimer: ReturnType<typeof setTimeout> | undefined

    function clearScanTimer(): void {
        if (scanTimer !== undefined) {
            clearTimeout(scanTimer)
            scanTimer = undefined
        }
    }

    function flushSearch(): void {
        clearScanTimer()
        if (debouncedQuery.value !== query.value) {
            debouncedQuery.value = query.value
        }
    }

    function isFindEnabled(): boolean {
        const optEnabled = options.enabled === undefined ? true : Boolean(toValue(options.enabled))
        return optEnabled && options.schema.value.capabilities.find_replace === true
    }

    function getMaxChangesPerBatch(): number {
        const configured = options.schema.value.batch_editing?.max_changes_per_batch
        if (typeof configured === 'number' && Number.isFinite(configured) && configured > 0) {
            return Math.trunc(configured)
        }
        return DEFAULT_MAX_CHANGES_PER_BATCH
    }

    watch(query, (nextQuery) => {
        clearScanTimer()
        if (nextQuery === '' || debounceMs === 0) {
            debouncedQuery.value = nextQuery
            return
        }
        scanTimer = setTimeout(() => {
            scanTimer = undefined
            debouncedQuery.value = nextQuery
        }, debounceMs)
    })

    const loadedRowCount = computed(() => options.rows.value.length)
    const canReplace = computed(
        () =>
            options.schema.value.capabilities.find_replace_edit === true &&
            options.schema.value.capabilities.batch_cell_editing === true,
    )

    const regexError = computed<string | null>(() => {
        if (!useRegex.value || query.value === '') {
            return null
        }
        const result = validateSafeRegex(query.value, matchCase.value ? '' : 'i')
        if (result.ok) {
            return null
        }
        return (
            result.error ||
            translate(
                options.schema.value,
                options.pluginTranslator,
                'spreadsheet.invalid_regex',
            )
        )
    })

    const matches = computed<readonly GridFindMatch[]>(() => {
        if (debouncedQuery.value === '' || regexError.value !== null) {
            return []
        }
        return findCellMatches(options.rows.value, options.columns.value, options.dirtyCells.value, {
            query: debouncedQuery.value,
            matchCase: matchCase.value,
            wholeCell: wholeCell.value,
            useRegex: useRegex.value,
            scope: scope.value,
            range: options.activeRange?.value ?? null,
            schema: options.schema.value,
            formatters: options.formatters,
        })
    })

    watch(
        matches,
        (nextMatches) => {
            if (nextMatches.length === 0) {
                activeMatchIndex.value = -1
            } else if (
                activeMatchIndex.value < 0 ||
                activeMatchIndex.value >= nextMatches.length
            ) {
                activeMatchIndex.value = 0
            }
        },
        { immediate: true },
    )

    const activeMatch = computed<GridFindMatch | null>(() => {
        const idx = activeMatchIndex.value
        if (idx < 0 || idx >= matches.value.length) {
            return null
        }
        return matches.value[idx] ?? null
    })

    function open(nextMode: GridFindReplaceMode = 'find'): void {
        if (!isFindEnabled()) {
            return
        }
        mode.value = nextMode === 'replace' && canReplace.value ? 'replace' : 'find'
        isOpen.value = true
    }

    function close(): void {
        isOpen.value = false
    }

    function nextMatch(): void {
        flushSearch()
        const count = matches.value.length
        if (count === 0) {
            activeMatchIndex.value = -1
            return
        }
        activeMatchIndex.value =
            activeMatchIndex.value < 0 ? 0 : (activeMatchIndex.value + 1) % count
    }

    function prevMatch(): void {
        flushSearch()
        const count = matches.value.length
        if (count === 0) {
            activeMatchIndex.value = -1
            return
        }
        activeMatchIndex.value =
            activeMatchIndex.value <= 0 ? count - 1 : activeMatchIndex.value - 1
    }

    function prepareReplacementEntry(
        match: GridFindMatch,
        rowMap?: ReadonlyMap<string, TableRow>,
        colMap?: ReadonlyMap<string, ColumnSchema>,
    ):
        | { ok: true; entry: SpreadsheetMutationEntry; row: TableRow }
        | { ok: false; reason: SkippedCellReason } {
        const row = rowMap
            ? rowMap.get(match.rowKey)
            : options.rows.value.find((item) => item._key === match.rowKey)
        const col = colMap
            ? colMap.get(match.colKey)
            : options.columns.value.find((item) => item.key === match.colKey)
        if (!row || !col) {
            return { ok: false, reason: 'out_of_bounds' }
        }
        const editability = isCellEditableForRow(row, col, options.lockedByOtherKeys?.value)
        if (!editability.editable) {
            return { ok: false, reason: editability.reason }
        }

        const nextText = applyCellReplacement(match.text, query.value, replacement.value, {
            matchCase: matchCase.value,
            wholeCell: wholeCell.value,
            useRegex: useRegex.value,
        })
        const coerced = coerceCellInput(nextText, col, row, options.schema.value)
        if (!coerced.ok) {
            return { ok: false, reason: coerced.reason }
        }

        return {
            ok: true,
            row,
            entry: {
                rowKey: match.rowKey,
                colKey: match.colKey,
                value: coerced.value,
                interaction: coerced.interaction,
                payload: { value: coerced.value },
            },
        }
    }

    function replaceCurrent(): boolean {
        flushSearch()
        if (!canReplace.value || regexError.value !== null || !activeMatch.value) {
            return false
        }
        const prepared = prepareReplacementEntry(activeMatch.value)
        if (!prepared.ok) {
            const msg = `Cannot replace cell (${prepared.reason}).`
            statusMessage.value = msg
            options.onNotify?.(msg, 'warning')
            return false
        }
        const summary = options.stageSpreadsheetMutations([prepared.entry], 'replace')
        if (summary.stagedCount > 0) {
            statusMessage.value = `Replaced 1 cell.`
            return true
        }
        return false
    }

    function replaceAll(): SpreadsheetBatchSummary {
        flushSearch()
        const skippedByReason = createEmptySkippedCounts()
        if (!canReplace.value || regexError.value !== null || matches.value.length === 0) {
            return { stagedCount: 0, skippedCount: 0, skippedByReason }
        }

        const rowMap = new Map<string, TableRow>()
        for (const row of options.rows.value) {
            rowMap.set(row._key, row)
        }
        const colMap = new Map<string, ColumnSchema>()
        for (const col of options.columns.value) {
            colMap.set(col.key, col)
        }

        const maxChanges = getMaxChangesPerBatch()
        const projectedKeys = new Set(options.dirtyCells.value.keys())
        const entries: SpreadsheetMutationEntry[] = []
        let exceededBatchLimit = false

        for (const match of matches.value) {
            const prepared = prepareReplacementEntry(match, rowMap, colMap)
            if (!prepared.ok) {
                skippedByReason[prepared.reason]++
                continue
            }
            const cellKey = gridCellCoordKey(match.rowKey, match.colKey)
            const existingDirty = options.dirtyCells.value.get(cellKey)
            const originalValue =
                existingDirty !== undefined && existingDirty.originalValue !== undefined
                    ? existingDirty.originalValue
                    : (prepared.row.cells[match.colKey] ?? null)
            if (Object.is(prepared.entry.value, originalValue)) {
                projectedKeys.delete(cellKey)
            } else {
                projectedKeys.add(cellKey)
            }
            entries.push(prepared.entry)
            if (projectedKeys.size > maxChanges) {
                exceededBatchLimit = true
                break
            }
        }

        if (exceededBatchLimit) {
            const requested = Math.max(projectedKeys.size, matches.value.length)
            const msg = translate(
                options.schema.value,
                options.pluginTranslator,
                'spreadsheet.batch_limit_exceeded',
                { requested, max: maxChanges },
            )
            statusMessage.value = msg
            options.onNotify?.(msg, 'error')
            return {
                stagedCount: 0,
                skippedCount: sumSkipped(skippedByReason),
                skippedByReason,
            }
        }

        const batchSummary = options.stageSpreadsheetMutations(entries, 'replace all')
        const combinedSkippedByReason: Record<SkippedCellReason, number> = {
            locked: skippedByReason.locked + batchSummary.skippedByReason.locked,
            masked: skippedByReason.masked + batchSummary.skippedByReason.masked,
            unauthorized: skippedByReason.unauthorized + batchSummary.skippedByReason.unauthorized,
            non_editable: skippedByReason.non_editable + batchSummary.skippedByReason.non_editable,
            invalid_coercion:
                skippedByReason.invalid_coercion + batchSummary.skippedByReason.invalid_coercion,
            out_of_bounds:
                skippedByReason.out_of_bounds + batchSummary.skippedByReason.out_of_bounds,
        }
        const combinedSummary: SpreadsheetBatchSummary = {
            stagedCount: batchSummary.stagedCount,
            skippedCount: sumSkipped(combinedSkippedByReason),
            skippedByReason: combinedSkippedByReason,
        }

        if (batchSummary.stagedCount > 0 && entries.length !== matches.value.length) {
            const msg = `${translate(
                options.schema.value,
                options.pluginTranslator,
                'spreadsheet.staged_with_skipped',
                { staged: combinedSummary.stagedCount, skipped: combinedSummary.skippedCount },
            )}`
            statusMessage.value = msg
        } else if (entries.length === 0 && combinedSummary.skippedCount > 0) {
            const msg = `0 cells replaced (${combinedSummary.skippedCount} skipped).`
            statusMessage.value = msg
            options.onNotify?.(msg, 'warning')
        }

        return combinedSummary
    }

    const unregisterKeydown = options.registerKeydownDelegate?.(
        (event) => {
            if (!isFindEnabled() || options.isOverlayActive?.()) {
                return
            }
            if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) {
                return
            }
            const key = event.key.toLowerCase()
            if (key === 'f') {
                event.preventDefault()
                open('find')
                return true
            }
            if (key === 'h') {
                event.preventDefault()
                open(canReplace.value ? 'replace' : 'find')
                return true
            }
            return
        },
        { priority: 100, allowWithoutKeyboardNav: true },
    )

    onScopeDispose(() => {
        clearScanTimer()
        unregisterKeydown?.()
    })

    return {
        isOpen: isOpen as Readonly<Ref<boolean>>,
        mode: mode as Readonly<Ref<GridFindReplaceMode>>,
        query,
        replacement,
        matchCase,
        wholeCell,
        useRegex,
        regexError,
        scope,
        matches,
        activeMatchIndex: activeMatchIndex as Readonly<Ref<number>>,
        activeMatch,
        loadedRowCount,
        canReplace,
        statusMessage: statusMessage as Readonly<Ref<string>>,
        open,
        close,
        flushSearch,
        nextMatch,
        prevMatch,
        replaceCurrent,
        replaceAll,
    }
}

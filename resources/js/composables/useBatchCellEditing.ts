import { router } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import { parseBatchChangeErrorKey } from '../utils/batchErrors'
import type {
    DirtyCellChange,
    StageCellChangeOptions,
    TabulaTranslator,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type {
    BatchComponentInteractionItem,
    BatchComponentInteractionResponse,
    TablePrefillDraftEdit,
    TableRow,
} from '../types/wire'

export interface UseBatchCellEditingOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    pluginTranslator?: TabulaTranslator | undefined
    clearCellError: (rowKey: string, colKey: string | null) => void
    findExternalRow?: ((rowKey: string) => TableRow<TCells> | undefined) | undefined
    invokeBatchCellInteractions: (
        changes: BatchComponentInteractionItem[],
    ) => Promise<BatchComponentInteractionResponse<TCells>>
    initialDraftEdits?: readonly TablePrefillDraftEdit[] | undefined
}

export interface UseBatchCellEditingReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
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
}

export function useBatchCellEditing<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseBatchCellEditingOptions<TCells>,
): UseBatchCellEditingReturn<TCells> {
    const isBatchEditMode = shallowRef(false)
    const dirtyCells = shallowRef<ReadonlyMap<string, DirtyCellChange>>(new Map())
    const isOffline = shallowRef(
        typeof navigator !== 'undefined' && navigator.onLine === false,
    )
    const batchCommitError = shallowRef<string | null>(null)
    const isCommitting = shallowRef(false)

    const hasUnsavedChanges = computed(() => dirtyCells.value.size > 0)
    const aiStagedCount = computed(() => {
        let count = 0
        for (const entry of dirtyCells.value.values()) {
            if (entry.source === 'ai') {
                count++
            }
        }
        return count
    })

    let beforeUnloadAttached = false
    let removeInertiaBefore: (() => void) | null = null

    function handleBeforeUnload(event: BeforeUnloadEvent): void {
        if (!hasUnsavedChanges.value) {
            return
        }
        event.preventDefault()
        event.returnValue = ''
    }

    function attachNavigationGuards(): void {
        if (typeof window !== 'undefined' && !beforeUnloadAttached) {
            window.addEventListener('beforeunload', handleBeforeUnload)
            beforeUnloadAttached = true
        }
        if (removeInertiaBefore === null && typeof router?.on === 'function') {
            removeInertiaBefore = router.on('before', () => {
                if (!hasUnsavedChanges.value) {
                    return true
                }
                const message = translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'batch.unsaved_confirm',
                )
                if (typeof window !== 'undefined' && typeof window.confirm === 'function') {
                    return window.confirm(message)
                }
                return false
            })
        }
    }

    function detachNavigationGuards(): void {
        if (typeof window !== 'undefined' && beforeUnloadAttached) {
            window.removeEventListener('beforeunload', handleBeforeUnload)
            beforeUnloadAttached = false
        }
        if (removeInertiaBefore !== null) {
            removeInertiaBefore()
            removeInertiaBefore = null
        }
    }

    function handleOnline(): void {
        isOffline.value = false
    }

    function handleOffline(): void {
        isOffline.value = true
    }

    if (typeof window !== 'undefined') {
        window.addEventListener('online', handleOnline)
        window.addEventListener('offline', handleOffline)
    }

    watch(
        hasUnsavedChanges,
        (dirty) => {
            if (dirty) {
                attachNavigationGuards()
            } else {
                detachNavigationGuards()
            }
        },
        { immediate: true, flush: 'sync' },
    )

    onScopeDispose(() => {
        detachNavigationGuards()
        if (typeof window !== 'undefined') {
            window.removeEventListener('online', handleOnline)
            window.removeEventListener('offline', handleOffline)
        }
    })

    function toggleBatchEditMode(enabled?: boolean): void {
        const next = enabled ?? !isBatchEditMode.value
        if (next && !options.schema.value.capabilities.batch_cell_editing) {
            return
        }
        isBatchEditMode.value = next
    }

    function resolveRow(rowKey: string): TableRow<TCells> | undefined {
        return (
            options.rows.value.find((row) => row._key === rowKey) ??
            options.findExternalRow?.(rowKey)
        )
    }

    function applyStageCellChange(
        rowKey: string,
        columnKey: string,
        value: unknown,
        stageOptions?: StageCellChangeOptions,
        defaultSourceToUser = true,
    ): void {
        const cellKey = `${rowKey}:${columnKey}`
        const existing = dirtyCells.value.get(cellKey)
        const currentRow = resolveRow(rowKey)
        const originalValue =
            existing !== undefined && existing.originalValue !== undefined
                ? existing.originalValue
                : stageOptions?.originalValue !== undefined
                  ? stageOptions.originalValue
                  : currentRow !== undefined
                    ? (currentRow.cells[columnKey] ?? null)
                    : undefined

        const nextMap = new Map(dirtyCells.value)
        if (Object.is(value, originalValue)) {
            nextMap.delete(cellKey)
        } else {
            const source =
                stageOptions?.source !== undefined
                    ? stageOptions.source
                    : defaultSourceToUser
                      ? 'user'
                      : existing?.source
            const rowLabel =
                stageOptions?.rowLabel !== undefined ? stageOptions.rowLabel : existing?.rowLabel
            const columnLabel =
                stageOptions?.columnLabel !== undefined
                    ? stageOptions.columnLabel
                    : existing?.columnLabel
            const currentDisplay =
                stageOptions?.currentDisplay !== undefined
                    ? stageOptions.currentDisplay
                    : existing !== undefined
                      ? existing.currentDisplay
                      : undefined
            const proposedDisplay =
                stageOptions?.proposedDisplay !== undefined
                    ? stageOptions.proposedDisplay
                    : undefined
            const requiresConfirm =
                stageOptions?.requiresConfirm !== undefined
                    ? stageOptions.requiresConfirm
                    : existing?.requiresConfirm

            nextMap.set(cellKey, {
                rowKey,
                column: columnKey,
                interaction: stageOptions?.interaction ?? 'update',
                value,
                originalValue,
                payload: stageOptions?.payload ?? { value },
                version:
                    stageOptions?.version !== undefined
                        ? stageOptions.version
                        : (existing?.version ?? currentRow?._version ?? null),
                ...(source !== undefined ? { source } : {}),
                ...(rowLabel !== undefined ? { rowLabel } : {}),
                ...(columnLabel !== undefined ? { columnLabel } : {}),
                ...(currentDisplay !== undefined ? { currentDisplay } : {}),
                ...(proposedDisplay !== undefined ? { proposedDisplay } : {}),
                ...(requiresConfirm !== undefined ? { requiresConfirm } : {}),
            })
        }

        dirtyCells.value = nextMap
        batchCommitError.value = null
        options.clearCellError(rowKey, columnKey)
    }

    function stageCellChange(
        rowKey: string,
        columnKey: string,
        value: unknown,
        stageOptions?: StageCellChangeOptions,
    ): void {
        applyStageCellChange(rowKey, columnKey, value, stageOptions, true)
    }

    function revertCellChange(rowKey: string, columnKey: string): void {
        const cellKey = `${rowKey}:${columnKey}`
        if (dirtyCells.value.has(cellKey)) {
            const nextMap = new Map(dirtyCells.value)
            nextMap.delete(cellKey)
            dirtyCells.value = nextMap
        }
        batchCommitError.value = null
        options.clearCellError(rowKey, columnKey)
    }

    function discardAiStagedChanges(): void {
        const nextMap = new Map<string, DirtyCellChange>()
        for (const [key, entry] of dirtyCells.value.entries()) {
            if (entry.source === 'ai') {
                options.clearCellError(entry.rowKey, entry.column)
            } else {
                nextMap.set(key, entry)
            }
        }
        dirtyCells.value = nextMap
        if (nextMap.size === 0) {
            batchCommitError.value = null
        }
    }

    if (
        options.schema.value.capabilities.batch_cell_editing === true &&
        options.initialDraftEdits &&
        options.initialDraftEdits.length > 0
    ) {
        const validColumnKeys = new Set(options.schema.value.columns.map((col) => col.key))
        const validDrafts = options.initialDraftEdits.filter(
            (draft) => draft.row_key !== '' && validColumnKeys.has(draft.column),
        )
        if (validDrafts.length > 0) {
            isBatchEditMode.value = true
            for (const draft of validDrafts) {
                const matchedRow = resolveRow(draft.row_key)
                applyStageCellChange(
                    draft.row_key,
                    draft.column,
                    draft.value,
                    {
                        interaction: draft.interaction || 'update',
                        payload: { value: draft.value },
                        version: matchedRow?._version ?? null,
                    },
                    false,
                )
            }
        }
    }

    function discardBatchChanges(): void {
        for (const entry of dirtyCells.value.values()) {
            options.clearCellError(entry.rowKey, entry.column)
        }
        dirtyCells.value = new Map()
        batchCommitError.value = null
        isOffline.value = typeof navigator !== 'undefined' && navigator.onLine === false
    }

    async function commitBatchChanges(): Promise<BatchComponentInteractionResponse<TCells>> {
        if (dirtyCells.value.size === 0) {
            return { ok: true, updated_rows: [], count: 0 }
        }

        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            isOffline.value = true
            batchCommitError.value = translate(
                options.schema.value,
                options.pluginTranslator,
                'errors.offline',
            )
            return { ok: false, updated_rows: [], count: 0 }
        }

        const changes: BatchComponentInteractionItem[] = Array.from(dirtyCells.value.values()).map(
            (entry) => ({
                row_key: entry.rowKey,
                column: entry.column,
                interaction: entry.interaction,
                payload: entry.payload,
                version: entry.version,
            }),
        )

        isCommitting.value = true
        batchCommitError.value = null

        try {
            const response = await options.invokeBatchCellInteractions(changes)
            const failedKeys = new Set<string>()
            const conflictVersions = new Map<string, string | null>()

            for (const key of Object.keys(response.cell_errors ?? {})) {
                failedKeys.add(key)
            }

            for (const conflict of response.conflicts ?? []) {
                const key = `${conflict.row_key}:${conflict.column ?? '_row'}`
                failedKeys.add(key)
                conflictVersions.set(key, conflict.row._version ?? null)
            }

            if (response.errors) {
                for (const errorKey of Object.keys(response.errors)) {
                    const index = parseBatchChangeErrorKey(errorKey)
                    const item = index !== null ? changes[index] : undefined
                    if (item) {
                        failedKeys.add(`${item.row_key}:${item.column ?? '_row'}`)
                    }
                }
            }

            isOffline.value = false

            if (response.ok === true && failedKeys.size === 0 && response.partial !== true) {
                dirtyCells.value = new Map()
                batchCommitError.value = null
                return response
            }

            const submittedKeys = new Set(
                changes.map((c) => `${c.row_key}:${c.column ?? '_row'}`),
            )
            const updatedRowKeys = new Set(response.updated_rows.map((row) => row._key))
            const nextMap = new Map<string, DirtyCellChange>()
            for (const [key, entry] of dirtyCells.value.entries()) {
                if (!submittedKeys.has(key)) {
                    nextMap.set(key, entry)
                    continue
                }
                if (failedKeys.has(key)) {
                    nextMap.set(
                        key,
                        conflictVersions.has(key)
                            ? { ...entry, version: conflictVersions.get(key) ?? null }
                            : entry,
                    )
                } else if (failedKeys.size === 0 && !updatedRowKeys.has(entry.rowKey)) {
                    nextMap.set(key, entry)
                }
            }
            dirtyCells.value = nextMap

            const firstCellError = Object.values(response.cell_errors ?? {})
                .flat()
                .find((msg) => typeof msg === 'string' && msg !== '')
            const firstFieldError = Object.values(response.errors ?? {})
                .flat()
                .find((msg) => typeof msg === 'string' && msg !== '')
            batchCommitError.value =
                firstCellError ?? firstFieldError ?? 'Some changes failed validation.'

            return response
        } catch (err) {
            if (err instanceof TableHttpError) {
                isOffline.value = false
                batchCommitError.value = resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                )
                if (err.isVersionConflict) {
                    const nextMap = new Map(dirtyCells.value)
                    const conflicts = err.payload?.conflicts ?? []
                    for (const conflict of conflicts) {
                        const nextVersion = conflict.row._version ?? null
                        if (conflict.column !== null && conflict.column !== undefined) {
                            const key = `${conflict.row_key}:${conflict.column}`
                            const existing = nextMap.get(key)
                            if (existing) {
                                nextMap.set(key, { ...existing, version: nextVersion })
                            }
                        } else {
                            for (const [key, entry] of nextMap.entries()) {
                                if (entry.rowKey === conflict.row_key) {
                                    nextMap.set(key, { ...entry, version: nextVersion })
                                }
                            }
                        }
                    }
                    if (conflicts.length === 0 && err.payload?.row) {
                        const freshRow = err.payload.row
                        const nextVersion = freshRow._version ?? null
                        for (const [key, entry] of nextMap.entries()) {
                            if (entry.rowKey === freshRow._key) {
                                nextMap.set(key, { ...entry, version: nextVersion })
                            }
                        }
                    }
                    dirtyCells.value = nextMap
                }
            } else {
                isOffline.value = true
                batchCommitError.value = translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.offline',
                )
            }
            return { ok: false, updated_rows: [], count: 0 }
        } finally {
            isCommitting.value = false
        }
    }

    return {
        isBatchEditMode: isBatchEditMode as Readonly<Ref<boolean>>,
        toggleBatchEditMode,
        dirtyCells: dirtyCells as Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>,
        hasUnsavedChanges,
        isOffline: isOffline as Readonly<Ref<boolean>>,
        batchCommitError: batchCommitError as Readonly<Ref<string | null>>,
        isCommittingBatch: computed(() => isCommitting.value),
        stageCellChange,
        revertCellChange,
        discardAiStagedChanges,
        aiStagedCount,
        commitBatchChanges,
        discardBatchChanges,
    }
}

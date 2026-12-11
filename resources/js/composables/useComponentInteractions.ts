import { onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import { mapBatchErrorsToCellIds } from '../utils/batchErrors'
import type {
    InvokeInteractionOptions,
    InvokeViewModeActionOptions,
    PendingInteractionConfirm,
    TabulaTranslator,
} from '../types/components'
import type {
    ColumnComponentInteractionSchema,
    TableSchema,
} from '../types/schema'
import type { TableTransport, TransportConnection } from '../types/transport'
import type {
    BatchComponentInteractionItem,
    BatchComponentInteractionResponse,
    ComponentInteractionError,
    ComponentInteractionResponse,
    TableEndpoints,
    TableRow,
    UndoTokenPayload,
} from '../types/wire'

export interface UseComponentInteractionsOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    transport: TableTransport<TableRow<TCells>>
    connection: TransportConnection<TableRow<TCells>>
    precognitionEnabled: ComputedRef<boolean>
    pluginTranslator?: TabulaTranslator | undefined
    findExternalRow?: ((rowKey: string) => TableRow<TCells> | undefined) | undefined
    onExternalPatchRows?: ((rows: readonly TableRow<TCells>[]) => void) | undefined
    onUndoToken?: ((undo: UndoTokenPayload) => void) | undefined
    onInteractionResult?: ((result: ComponentInteractionResponse<TCells>) => void) | undefined
    onInteractionError?: ((error: ComponentInteractionError) => void) | undefined
}

export interface UseComponentInteractionsReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    busyCells: Readonly<Ref<ReadonlySet<string>>>
    cellErrors: Readonly<Ref<Record<string, string>>>
    pendingInteractionConfirm: Readonly<Ref<PendingInteractionConfirm | null>>
    clearCellError: (rowKey: string, colKey: string | null) => void
    confirmPendingInteraction: () => Promise<void>
    cancelPendingInteraction: () => void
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
    ) => Promise<BatchComponentInteractionResponse<TCells>>
}

export function useComponentInteractions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseComponentInteractionsOptions<TCells>,
): UseComponentInteractionsReturn<TCells> {
    const busyCells = shallowRef<ReadonlySet<string>>(new Set())
    const cellErrors = shallowRef<Record<string, string>>({})
    const pendingInteractionConfirm = shallowRef<PendingInteractionConfirm | null>(null)

    let confirmResolver: ((confirmed: boolean) => void) | null = null

    onScopeDispose(() => {
        if (confirmResolver !== null) {
            confirmResolver(false)
            confirmResolver = null
        }
        pendingInteractionConfirm.value = null
    })

    function cellIdentity(rowKey: string, colKey: string | null): string {
        return `${rowKey}:${colKey ?? '_row'}`
    }

    function clearCellError(rowKey: string, colKey: string | null): void {
        const id = cellIdentity(rowKey, colKey)
        if (!(id in cellErrors.value)) {
            return
        }
        const next = { ...cellErrors.value }
        delete next[id]
        cellErrors.value = next
    }

    function setCellError(id: string, message: string): void {
        cellErrors.value = {
            ...cellErrors.value,
            [id]: message,
        }
    }

    function findInteractionSchema(
        colKey: string | null,
        interactionName: string,
    ): ColumnComponentInteractionSchema | undefined {
        if (colKey === null) {
            return options.schema.value.row_component?.interactions.find(
                (entry) => entry.name === interactionName,
            )
        }
        const column = options.schema.value.columns.find((col) => col.key === colKey)
        return column?.component.interactions.find((entry) => entry.name === interactionName)
    }

    async function confirmPendingInteraction(): Promise<void> {
        const resolver = confirmResolver
        confirmResolver = null
        pendingInteractionConfirm.value = null
        resolver?.(true)
    }

    function cancelPendingInteraction(): void {
        const resolver = confirmResolver
        confirmResolver = null
        pendingInteractionConfirm.value = null
        resolver?.(false)
    }

    function markBusy(ids: readonly string[], busy: boolean): void {
        const next = new Set(busyCells.value)
        for (const id of ids) {
            if (busy) {
                next.add(id)
            } else {
                next.delete(id)
            }
        }
        busyCells.value = next
    }

    function patchConnectionRows(nextRows: readonly TableRow<TCells>[]): void {
        if (nextRows.length === 0) {
            return
        }
        if (options.connection.patchRows) {
            options.connection.patchRows(nextRows)
            return
        }
        for (const row of nextRows) {
            options.connection.patchRow(row._key, row)
        }
    }

    function patchTargetRows(nextRows: readonly TableRow<TCells>[]): void {
        if (nextRows.length === 0) {
            return
        }
        patchConnectionRows(nextRows)
        options.onExternalPatchRows?.(nextRows)
    }

    function resolveExistingRow(rowKey: string): TableRow<TCells> | undefined {
        return (
            options.rows.value.find((row) => row._key === rowKey) ??
            options.findExternalRow?.(rowKey)
        )
    }

    async function applyMutationResponse(
        response: ComponentInteractionResponse<TCells>,
    ): Promise<ComponentInteractionResponse<TCells>> {
        if (response.refresh === 'table') {
            await options.connection.refresh({ forceWriteConnection: true })
        } else {
            const toPatch: TableRow<TCells>[] = []
            if (response.refresh === 'row' && response.row) {
                toPatch.push(response.row)
            }
            if (Array.isArray(response.affected_rows) && response.affected_rows.length > 0) {
                toPatch.push(...response.affected_rows)
            }
            if (toPatch.length > 0) {
                patchTargetRows(toPatch)
            }
        }

        if (response.undo) {
            options.onUndoToken?.(response.undo)
        }

        options.onInteractionResult?.(response)
        return response
    }

    function handleMutationError(
        err: unknown,
        rowKey: string,
        colKey: string | null,
        interaction: string,
        rollbackRow?: TableRow<TCells>,
    ): never {
        if (rollbackRow) {
            patchTargetRows([rollbackRow])
        }

        const resolvedMessage = resolveHttpErrorMessage(
            err,
            options.schema.value,
            options.pluginTranslator,
            'errors.generic',
        )
        let interactionError: ComponentInteractionError
        if (err instanceof TableHttpError) {
            const freshRow = err.payload?.row as TableRow<TCells> | undefined
            if (err.isVersionConflict && freshRow) {
                patchTargetRows([freshRow])
            }
            interactionError = {
                rowKey,
                column: colKey,
                interaction,
                status: err.status,
                code: err.code,
                message: resolvedMessage,
                errors: err.errors,
            }
        } else {
            interactionError = {
                rowKey,
                column: colKey,
                interaction,
                status: 0,
                code: null,
                message: resolvedMessage,
                errors: {},
            }
        }

        setCellError(cellIdentity(rowKey, colKey), interactionError.message)
        options.onInteractionError?.(interactionError)
        throw err
    }

    async function invokeCellInteraction(
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload: Record<string, unknown> = {},
        interactionOptions: InvokeInteractionOptions = {},
    ): Promise<ComponentInteractionResponse<TCells>> {
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }

        if (!interactionOptions.skipConfirm) {
            const interactionSchema = findInteractionSchema(colKey, interaction)
            if (interactionSchema?.confirm) {
                if (confirmResolver !== null) {
                    confirmResolver(false)
                    confirmResolver = null
                }
                pendingInteractionConfirm.value = {
                    rowKey,
                    column: colKey,
                    interaction,
                    payload,
                    options: interactionOptions,
                    confirm: interactionSchema.confirm,
                }
                const confirmed = await new Promise<boolean>((resolve) => {
                    confirmResolver = resolve
                })
                if (!confirmed) {
                    return {
                        ok: false,
                        status: 'info',
                        refresh: 'none',
                        meta: { cancelled: true },
                    }
                }
            }
        }

        const id = cellIdentity(rowKey, colKey)
        const existingRow = resolveExistingRow(rowKey)
        markBusy([id], true)
        clearCellError(rowKey, colKey)

        let rollbackRow: TableRow<TCells> | undefined
        if (
            existingRow &&
            colKey !== null &&
            interactionOptions.optimisticValue !== undefined
        ) {
            rollbackRow = existingRow
            const optimisticRow: TableRow<TCells> = {
                ...existingRow,
                cells: {
                    ...existingRow.cells,
                    [colKey]: interactionOptions.optimisticValue,
                },
            }
            patchTargetRows([optimisticRow])
        }

        try {
            const response = await options.transport.mutateSet<ComponentInteractionResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'component_interaction',
                    row_key: rowKey,
                    column: colKey,
                    interaction,
                    payload,
                    version: existingRow?._version ?? null,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            return await applyMutationResponse(response)
        } catch (err) {
            return handleMutationError(err, rowKey, colKey, interaction, rollbackRow)
        } finally {
            markBusy([id], false)
        }
    }

    async function invokeViewModeAction(
        mode: string,
        rowKey: string,
        action: string,
        payload: Record<string, unknown> = {},
        actionOptions: InvokeViewModeActionOptions<TCells> = {},
    ): Promise<ComponentInteractionResponse<TCells>> {
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }

        const viewColKey = `view:${mode}`
        const id = cellIdentity(rowKey, viewColKey)
        const existingRow = resolveExistingRow(rowKey)
        markBusy([id], true)
        clearCellError(rowKey, viewColKey)

        let rollbackRow: TableRow<TCells> | undefined
        if (existingRow && actionOptions.optimisticPatch) {
            rollbackRow = existingRow
            patchTargetRows([actionOptions.optimisticPatch(existingRow)])
        }

        try {
            const response = await options.transport.mutateSet<ComponentInteractionResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'view_mode_action',
                    mode,
                    action,
                    row_key: rowKey,
                    payload,
                    version: existingRow?._version ?? null,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            return await applyMutationResponse(response)
        } catch (err) {
            return handleMutationError(err, rowKey, viewColKey, `${mode}:${action}`, rollbackRow)
        } finally {
            markBusy([id], false)
        }
    }

    async function validateCellInteraction(
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload: Record<string, unknown> = {},
        validateOnly?: string[],
    ): Promise<boolean> {
        if (!options.precognitionEnabled.value) {
            return true
        }
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            return true
        }

        const id = cellIdentity(rowKey, colKey)
        const existingRow = resolveExistingRow(rowKey)

        try {
            await options.transport.mutateSet(
                setEndpoint,
                {
                    operation: 'component_interaction',
                    row_key: rowKey,
                    column: colKey,
                    interaction,
                    payload,
                    version: existingRow?._version ?? null,
                },
                {
                    precognition: {
                        ...(validateOnly !== undefined ? { validateOnly } : {}),
                    },
                },
            )
            clearCellError(rowKey, colKey)
            return true
        } catch (err) {
            if (err instanceof TableHttpError && err.status === 422) {
                const firstFieldErrors = err.errors['value'] ?? Object.values(err.errors)[0]
                const message = firstFieldErrors?.[0] ?? err.message
                setCellError(id, message)
                return false
            }
            return false
        }
    }

    async function invokeBatchCellInteractions(
        changes: BatchComponentInteractionItem[],
    ): Promise<BatchComponentInteractionResponse<TCells>> {
        if (changes.length === 0) {
            return { ok: true, updated_rows: [], count: 0 }
        }
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }

        const ids = changes.map((item) => cellIdentity(item.row_key, item.column))
        markBusy(ids, true)
        for (const item of changes) {
            clearCellError(item.row_key, item.column)
        }

        try {
            const response = await options.transport.mutateSet<BatchComponentInteractionResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'batch_component_interaction',
                    changes,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            const toPatch: TableRow<TCells>[] = [...response.updated_rows]
            if (Array.isArray(response.affected_rows) && response.affected_rows.length > 0) {
                toPatch.push(...response.affected_rows)
            }
            patchTargetRows(toPatch)

            const nextErrors = { ...cellErrors.value }
            let hasNewErrors = false

            if (Array.isArray(response.conflicts) && response.conflicts.length > 0) {
                patchTargetRows(
                    response.conflicts.map((conflict) => conflict.row as TableRow<TCells>),
                )
                for (const conflict of response.conflicts) {
                    const conflictId = cellIdentity(conflict.row_key, conflict.column)
                    if (!(conflictId in nextErrors)) {
                        nextErrors[conflictId] = 'Version conflict'
                        hasNewErrors = true
                    }
                }
            }

            if (response.cell_errors && Object.keys(response.cell_errors).length > 0) {
                for (const [cellKey, messages] of Object.entries(response.cell_errors)) {
                    if (Array.isArray(messages) && messages[0]) {
                        nextErrors[cellKey] = messages[0]
                        hasNewErrors = true
                    }
                }
            } else if (response.errors) {
                for (const [cellId, message] of Object.entries(
                    mapBatchErrorsToCellIds(response.errors, changes),
                )) {
                    nextErrors[cellId] = message
                    hasNewErrors = true
                }
            }

            if (hasNewErrors) {
                cellErrors.value = nextErrors
            }

            return response
        } catch (err) {
            if (err instanceof TableHttpError) {
                if (err.isVersionConflict) {
                    const conflicts = err.payload?.conflicts
                    if (Array.isArray(conflicts) && conflicts.length > 0) {
                        patchTargetRows(
                            conflicts.map((conflict) => conflict.row as TableRow<TCells>),
                        )
                        const nextErrors = { ...cellErrors.value }
                        for (const conflict of conflicts) {
                            nextErrors[cellIdentity(conflict.row_key, conflict.column)] =
                                err.message
                        }
                        cellErrors.value = nextErrors
                    } else if (err.payload?.row) {
                        const freshRow = err.payload.row as TableRow<TCells>
                        patchTargetRows([freshRow])
                    }
                } else if (err.status === 422) {
                    cellErrors.value = {
                        ...cellErrors.value,
                        ...mapBatchErrorsToCellIds(err.errors, changes),
                    }
                }
            }
            throw err
        } finally {
            markBusy(ids, false)
        }
    }

    return {
        busyCells: busyCells as Readonly<Ref<ReadonlySet<string>>>,
        cellErrors: cellErrors as Readonly<Ref<Record<string, string>>>,
        pendingInteractionConfirm: pendingInteractionConfirm as Readonly<
            Ref<PendingInteractionConfirm | null>
        >,
        clearCellError,
        confirmPendingInteraction,
        cancelPendingInteraction,
        invokeCellInteraction,
        invokeViewModeAction,
        validateCellInteraction,
        invokeBatchCellInteractions,
    }
}

import {
    computed,
    getCurrentScope,
    nextTick,
    onScopeDispose,
    shallowRef,
    toValue,
    type Ref,
} from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import { getFormulaBridge } from '../utils/formulaBridge'
import { isAbortError } from '../utils/http'
import type {
    FormulaInputPayload,
    UseFormulaColumnsOptions,
    UseFormulaColumnsReturn,
    UseServerTableReturn,
} from '../types/components'
import type { TableFormulasSchema, TableSchema } from '../types/schema'
import type {
    DeleteFormulaColumnResponse,
    FormulaDiagnosticSchema,
    SaveFormulaColumnResponse,
    SetOperationPayload,
    TableEndpoints,
    ValidateFormulaResponse,
} from '../types/wire'

function buildOptionalFormulaFields(input: FormulaInputPayload): {
    decimals?: number
    currency?: string | null
    suffix?: string | null
    sql_sortable?: boolean
} {
    return {
        ...(input.decimals !== undefined ? { decimals: input.decimals } : {}),
        ...(input.currency !== undefined ? { currency: input.currency } : {}),
        ...(input.suffix !== undefined ? { suffix: input.suffix } : {}),
        ...(input.sql_sortable !== undefined ? { sql_sortable: input.sql_sortable } : {}),
    }
}

function isDiagnostic(value: unknown): value is FormulaDiagnosticSchema {
    return (
        value !== null &&
        typeof value === 'object' &&
        'code' in value &&
        typeof value.code === 'string' &&
        'offset' in value &&
        typeof value.offset === 'number' &&
        'length' in value &&
        typeof value.length === 'number'
    )
}

function extractFormulaError(
    err: unknown,
    schema?: TableSchema | null,
): {
    message: string
    diagnostic: FormulaDiagnosticSchema | null
} {
    if (err instanceof TableHttpError && err.status === 422) {
        const exprError = err.errors['expression']?.[0]
        const firstFieldError = Object.values(err.errors)[0]?.[0]
        const message =
            exprError ??
            firstFieldError ??
            resolveHttpErrorMessage(err, schema, undefined, 'errors.generic')
        const rawDiag = err.payload?.formula_diagnostic
        return {
            message,
            diagnostic: isDiagnostic(rawDiag) ? rawDiag : null,
        }
    }

    return {
        message: resolveHttpErrorMessage(err, schema, undefined, 'errors.generic'),
        diagnostic: null,
    }
}

export function useFormulaColumns<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    tableState: UseServerTableReturn<TCells>,
    options: UseFormulaColumnsOptions = {},
): UseFormulaColumnsReturn {
    const bridge = getFormulaBridge(tableState)

    const isValidating = shallowRef(false)
    const isSaving = shallowRef(false)
    const validationError = shallowRef<string | null>(null)
    const diagnostic = shallowRef<FormulaDiagnosticSchema | null>(null)
    const previewResult = shallowRef<ValidateFormulaResponse | null>(null)

    let activeValidationController: AbortController | null = null
    let validationSeq = 0

    function abortValidation(): void {
        if (activeValidationController !== null) {
            activeValidationController.abort()
            activeValidationController = null
        }
    }

    if (getCurrentScope() !== undefined) {
        onScopeDispose(() => {
            abortValidation()
        })
    }

    const formulas = computed<TableFormulasSchema | null>(
        () => tableState.schema.value.formulas ?? null,
    )

    const canManage = computed<boolean>(
        () =>
            tableState.schema.value.capabilities.formula_columns_manage === true &&
            formulas.value !== null,
    )

    const canCreateMore = computed<boolean>(() => {
        const currentFormulas = formulas.value
        return (
            canManage.value &&
            currentFormulas !== null &&
            currentFormulas.definitions.length < currentFormulas.max_columns
        )
    })

    const isPrecognitionEnabled = computed<boolean>(() =>
        Boolean(
            toValue(
                options.precognition ??
                    bridge?.precognitionEnabled.value ??
                    tableState.schema.value.capabilities.precognition,
            ),
        ),
    )

    function resolveEndpoints(): TableEndpoints | undefined {
        return options.endpoints !== undefined ? toValue(options.endpoints) : bridge?.endpoints.value
    }

    function resolveTransport() {
        return options.transport ?? bridge?.transport
    }

    function resolveRefresh() {
        return options.refresh ?? bridge?.refresh
    }

    function clearValidation(): void {
        abortValidation()
        validationSeq++
        isValidating.value = false
        validationError.value = null
        diagnostic.value = null
        previewResult.value = null
    }

    function applyPreviewResult(result: ValidateFormulaResponse): ValidateFormulaResponse {
        previewResult.value = result
        if (!result.valid) {
            diagnostic.value = result.diagnostic ?? null
            validationError.value = result.diagnostic?.message ?? 'Invalid formula expression.'
        } else {
            validationError.value = null
            diagnostic.value = null
        }
        return result
    }

    async function validateExpression(
        input: FormulaInputPayload,
        formulaId?: string | null,
    ): Promise<ValidateFormulaResponse | null> {
        const setEndpoint = resolveEndpoints()?.set
        const transport = resolveTransport()
        if (!setEndpoint || !transport) {
            return null
        }

        abortValidation()
        const controller = new AbortController()
        activeValidationController = controller
        const seq = ++validationSeq

        isValidating.value = true
        validationError.value = null
        diagnostic.value = null

        const optionalFields = buildOptionalFormulaFields(input)

        try {
            if (isPrecognitionEnabled.value) {
                const precogPayload: SetOperationPayload =
                    formulaId !== undefined && formulaId !== null && formulaId !== ''
                        ? {
                              operation: 'update_formula_column',
                              formula_id: formulaId,
                              label: input.label,
                              expression: input.expression,
                              format: input.format,
                              ...optionalFields,
                          }
                        : {
                              operation: 'save_formula_column',
                              ...(input.key !== undefined ? { key: input.key } : {}),
                              label: input.label,
                              expression: input.expression,
                              format: input.format,
                              ...optionalFields,
                          }

                await transport.mutateSet(setEndpoint, precogPayload, {
                    precognition: {},
                    signal: controller.signal,
                })

                if (seq !== validationSeq || controller.signal.aborted) {
                    return null
                }
            }

            const preview = await transport.mutateSet<ValidateFormulaResponse>(
                setEndpoint,
                {
                    operation: 'validate_formula',
                    expression: input.expression,
                    format: input.format,
                    ...optionalFields,
                },
                { signal: controller.signal },
            )

            if (seq !== validationSeq || controller.signal.aborted) {
                return null
            }

            return applyPreviewResult(preview)
        } catch (err) {
            if (isAbortError(err) || controller.signal.aborted || seq !== validationSeq) {
                return null
            }
            const parsed = extractFormulaError(err, tableState.schema.value)
            validationError.value = parsed.message
            diagnostic.value = parsed.diagnostic
            previewResult.value = null
            return null
        } finally {
            if (seq === validationSeq) {
                isValidating.value = false
                if (activeValidationController === controller) {
                    activeValidationController = null
                }
            }
        }
    }

    async function executeFormulaMutation<TResponse>(
        payload: SetOperationPayload,
        resolveStaleSortKey?: (response: TResponse) => string | null,
    ): Promise<TResponse | null> {
        const setEndpoint = resolveEndpoints()?.set
        const transport = resolveTransport()
        if (!setEndpoint || !transport) {
            validationError.value = 'Table set endpoint is not configured.'
            return null
        }

        abortValidation()
        validationSeq++
        isValidating.value = false
        isSaving.value = true
        validationError.value = null
        diagnostic.value = null

        try {
            const response = await transport.mutateSet<TResponse>(setEndpoint, payload, {
                idempotencyKey: generateIdempotencyKey(),
            })
            const staleSortKey = resolveStaleSortKey?.(response) ?? null
            if (
                staleSortKey !== null &&
                tableState.queryState.value.sort.some((clause) => clause.column === staleSortKey)
            ) {
                bridge?.stripSortColumn(staleSortKey)
                await nextTick()
            }
            const refresh = resolveRefresh()
            if (refresh) {
                await refresh({
                    forceWriteConnection: true,
                    include: ['schema', 'rows', 'summaries'],
                })
            }
            return response
        } catch (err) {
            const parsed = extractFormulaError(err, tableState.schema.value)
            validationError.value = parsed.message
            diagnostic.value = parsed.diagnostic
            return null
        } finally {
            isSaving.value = false
        }
    }

    async function saveFormula(
        input: FormulaInputPayload,
    ): Promise<SaveFormulaColumnResponse | null> {
        return await executeFormulaMutation<SaveFormulaColumnResponse>({
            operation: 'save_formula_column',
            ...(input.key !== undefined ? { key: input.key } : {}),
            label: input.label,
            expression: input.expression,
            format: input.format,
            ...buildOptionalFormulaFields(input),
        })
    }

    async function updateFormula(
        formulaId: string,
        input: FormulaInputPayload,
    ): Promise<SaveFormulaColumnResponse | null> {
        return await executeFormulaMutation<SaveFormulaColumnResponse>(
            {
                operation: 'update_formula_column',
                formula_id: formulaId,
                label: input.label,
                expression: input.expression,
                format: input.format,
                ...buildOptionalFormulaFields(input),
            },
            (response) => (response.formula.sql_sortable === false ? response.formula.key : null),
        )
    }

    async function deleteFormula(
        formulaId: string,
    ): Promise<DeleteFormulaColumnResponse | null> {
        const deletedKey =
            formulas.value?.definitions.find((def) => def.id === formulaId)?.key ??
            tableState.schema.value.columns.find((col) => col.meta?.formula_id === formulaId)
                ?.key ??
            null

        return await executeFormulaMutation<DeleteFormulaColumnResponse>(
            {
                operation: 'delete_formula_column',
                formula_id: formulaId,
            },
            () => deletedKey,
        )
    }

    return {
        formulas,
        canManage,
        canCreateMore,
        isValidating: isValidating as Readonly<Ref<boolean>>,
        isSaving: isSaving as Readonly<Ref<boolean>>,
        validationError: validationError as Readonly<Ref<string | null>>,
        diagnostic: diagnostic as Readonly<Ref<FormulaDiagnosticSchema | null>>,
        previewResult: previewResult as Readonly<Ref<ValidateFormulaResponse | null>>,
        clearValidation,
        validateExpression,
        saveFormula,
        updateFormula,
        deleteFormula,
    }
}

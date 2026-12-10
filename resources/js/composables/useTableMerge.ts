import { computed, onScopeDispose, ref, shallowRef, type ComputedRef, type Ref } from 'vue'
import { translate } from '../formatters'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import { stripErrorKeyPrefix } from '../utils/actionFields'
import { isAbortError } from '../utils/http'
import type {
    ActionToastTone,
    MergeConflictState,
    MergeModalState,
    TabulaTranslator,
    UseTableMergeReturn,
} from '../types/components'
import type { ModalActionSchema, TableSchema } from '../types/schema'
import type { TableTransport, TransportConnection } from '../types/transport'
import type {
    ActionExecutionPayload,
    ActionResult,
    MergeFieldChoicePayload,
    MergeRecordsPreviewPayload,
    MergeRecordsPreviewResponse,
    TableEndpoints,
    TableRow,
} from '../types/wire'

export type { MergeConflictState, MergeModalState, UseTableMergeReturn } from '../types/components'

export interface UseTableMergeOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    transport: TableTransport<TableRow<TCells>>
    connection: TransportConnection<TableRow<TCells>>
    pluginTranslator?: TabulaTranslator | undefined
    clearSelection: () => void
    onActionResult?: ((result: ActionResult) => void) | undefined
    pushActionToast?:
        | ((message: string, tone?: ActionToastTone, durationMs?: number) => string)
        | undefined
    onError?: ((error: Error) => void) | undefined
}

const PREVIEW_DEBOUNCE_MS = 250

const CONFLICT_MESSAGE_KEYS: Record<string, string> = {
    merge_row_locked: 'merge.errors.row_locked',
    merge_version_conflict: 'merge.errors.version_conflict',
    merge_token_expired: 'merge.errors.token_expired',
    merge_token_invalid: 'merge.errors.token_expired',
    merge_plan_mismatch: 'merge.errors.plan_mismatch',
    merge_record_missing: 'merge.errors.record_missing',
}

function isSafeFieldKey(key: string): boolean {
    return key !== '__proto__' && key !== 'constructor' && key !== 'prototype'
}

export function useTableMerge<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseTableMergeOptions<TCells>): UseTableMergeReturn<TCells> {
    const action = shallowRef<ModalActionSchema | null>(null)
    const selectedRows = shallowRef<readonly TableRow<TCells>[]>([])
    const preview = shallowRef<MergeRecordsPreviewResponse | null>(null)
    const isLoadingPreview = shallowRef(false)
    const isCommitting = shallowRef(false)
    const previewError = shallowRef<string | null>(null)
    const commitError = shallowRef<string | null>(null)
    const fieldErrors = shallowRef<Record<string, string[]>>({})
    const conflictState = shallowRef<MergeConflictState | null>(null)
    const masterKey = shallowRef<string | null>(null)
    const fieldChoices = shallowRef<Record<string, MergeFieldChoicePayload>>({})
    const confirmPhrase = ref('')
    const approvalNote = ref('')
    const differencesOnly = ref(false)

    const userOverriddenFields = new Set<string>()
    const trackedRowVersions = new Map<string, string | null>()

    let previewTimer: ReturnType<typeof setTimeout> | undefined
    let previewAbortController: AbortController | null = null
    let previewSeq = 0
    let attemptToken: string | null = null
    let attemptIdempotencyKey: string | null = null

    function cancelPendingPreview(): void {
        if (previewTimer !== undefined) {
            clearTimeout(previewTimer)
            previewTimer = undefined
        }
        previewSeq++
        if (previewAbortController !== null) {
            previewAbortController.abort()
            previewAbortController = null
        }
    }

    onScopeDispose(() => {
        cancelPendingPreview()
    })

    const isOpen = computed<boolean>(() => action.value !== null)

    const dangerConfirmPhrase = computed<string | null>(() => {
        const previewPhrase = preview.value?.danger_confirm?.phrase
        if (typeof previewPhrase === 'string' && previewPhrase !== '') {
            return previewPhrase
        }
        const cfg = action.value?.merge_config
        if (
            cfg?.has_danger_confirm &&
            typeof cfg.danger_confirm_phrase === 'string' &&
            cfg.danger_confirm_phrase !== ''
        ) {
            return cfg.danger_confirm_phrase
        }
        return null
    })

    const canSubmitCommit = computed<boolean>(() => {
        if (
            preview.value === null ||
            !preview.value.can_commit ||
            previewError.value !== null ||
            isLoadingPreview.value ||
            isCommitting.value ||
            conflictState.value !== null
        ) {
            return false
        }
        const phrase = dangerConfirmPhrase.value
        if (phrase !== null && confirmPhrase.value.trim() !== phrase) {
            return false
        }
        return true
    })

    const modalState = computed<MergeModalState<TCells> | null>(() => {
        if (action.value === null) {
            return null
        }
        return {
            action: action.value,
            selectedRows: selectedRows.value,
            preview: preview.value,
            isLoadingPreview: isLoadingPreview.value,
            isCommitting: isCommitting.value,
            previewError: previewError.value,
            commitError: commitError.value,
            fieldErrors: fieldErrors.value,
            conflictState: conflictState.value,
            masterKey: masterKey.value,
            fieldChoices: fieldChoices.value,
            confirmPhrase: confirmPhrase.value,
            approvalNote: approvalNote.value,
            differencesOnly: differencesOnly.value,
        }
    })

    function collectRowVersions(): Record<string, string | null> {
        const versions: Record<string, string | null> = {}
        for (const row of selectedRows.value) {
            versions[row._key] = trackedRowVersions.has(row._key)
                ? (trackedRowVersions.get(row._key) ?? null)
                : (row._version ?? null)
        }
        return versions
    }

    function buildPreviewPayload(includeSelections: boolean): MergeRecordsPreviewPayload {
        const currentAction = action.value!
        const payload: MergeRecordsPreviewPayload = {
            scope: 'bulk',
            action: currentAction.key,
            keys: selectedRows.value.map((row) => row._key),
            row_versions: collectRowVersions(),
        }
        if (includeSelections) {
            if (masterKey.value !== null) {
                payload.master_key = masterKey.value
            }
            if (Object.keys(fieldChoices.value).length > 0) {
                payload.field_choices = { ...fieldChoices.value }
            }
        }
        return payload
    }

    async function executePreview(
        includeSelections = true,
    ): Promise<MergeRecordsPreviewResponse | null> {
        const currentAction = action.value
        if (!currentAction) {
            return null
        }

        cancelPendingPreview()
        const seq = ++previewSeq

        const previewEndpoint = options.endpoints.value.action_preview
        if (!previewEndpoint || typeof options.transport.previewAction !== 'function') {
            isLoadingPreview.value = false
            previewError.value = translate(
                options.schema.value,
                options.pluginTranslator,
                'merge.errors.preview_failed',
            )
            return null
        }

        const controller = new AbortController()
        previewAbortController = controller
        isLoadingPreview.value = true
        previewError.value = null

        try {
            const response = await options.transport.previewAction(
                previewEndpoint,
                buildPreviewPayload(includeSelections),
                { signal: controller.signal },
            )

            if (seq !== previewSeq || controller.signal.aborted || action.value === null) {
                return null
            }

            preview.value = response
            for (const rec of response.records) {
                trackedRowVersions.set(rec._key, rec._version)
            }

            if (response.merge_token !== attemptToken) {
                attemptToken = response.merge_token
                attemptIdempotencyKey = generateIdempotencyKey()
            }

            if (
                masterKey.value === null ||
                !response.records.some((rec) => rec._key === masterKey.value)
            ) {
                masterKey.value = response.master_key
            }

            const nextChoices: Record<string, MergeFieldChoicePayload> = {
                ...fieldChoices.value,
            }
            const nextFieldErrors: Record<string, string[]> = {}
            for (const field of response.fields) {
                if (!isSafeFieldKey(field.key)) {
                    continue
                }
                if (!Object.hasOwn(nextChoices, field.key)) {
                    nextChoices[field.key] = {
                        source: field.selected_source,
                        ...(field.selected_row_key !== null
                            ? { row_key: field.selected_row_key }
                            : {}),
                        ...(field.selected_source === 'custom'
                            ? { value: field.resolved_value }
                            : {}),
                    }
                }
                if (field.validation_errors.length > 0) {
                    nextFieldErrors[field.key] = [...field.validation_errors]
                }
            }
            fieldChoices.value = nextChoices
            fieldErrors.value = nextFieldErrors
            conflictState.value = null
            commitError.value = null
            return response
        } catch (err) {
            if (seq !== previewSeq || controller.signal.aborted || isAbortError(err)) {
                return null
            }

            const errorObj = err instanceof Error ? err : new Error(String(err))
            previewError.value =
                errorObj.message ||
                translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'merge.errors.preview_failed',
                )
            options.onError?.(errorObj)
            return null
        } finally {
            if (previewAbortController === controller) {
                previewAbortController = null
            }
            if (seq === previewSeq) {
                isLoadingPreview.value = false
            }
        }
    }

    function scheduleDebouncedPreview(): void {
        if (!action.value) {
            return
        }
        cancelPendingPreview()
        isLoadingPreview.value = true
        previewError.value = null
        previewTimer = setTimeout(() => {
            previewTimer = undefined
            void executePreview(true)
        }, PREVIEW_DEBOUNCE_MS)
    }

    async function open(
        targetAction: ModalActionSchema,
        rows: readonly TableRow<TCells>[],
    ): Promise<void> {
        cancelPendingPreview()
        userOverriddenFields.clear()
        trackedRowVersions.clear()

        for (const row of rows) {
            trackedRowVersions.set(row._key, row._version ?? null)
        }

        action.value = targetAction
        selectedRows.value = [...rows]
        preview.value = null
        isLoadingPreview.value = false
        isCommitting.value = false
        previewError.value = null
        commitError.value = null
        fieldErrors.value = {}
        conflictState.value = null
        masterKey.value = null
        fieldChoices.value = {}
        confirmPhrase.value = ''
        approvalNote.value = ''
        differencesOnly.value = Boolean(targetAction.merge_config?.differences_only_default ?? false)
        attemptToken = null
        attemptIdempotencyKey = null

        await executePreview(false)
    }

    function close(): void {
        cancelPendingPreview()
        userOverriddenFields.clear()
        trackedRowVersions.clear()
        action.value = null
        selectedRows.value = []
        preview.value = null
        isLoadingPreview.value = false
        isCommitting.value = false
        previewError.value = null
        commitError.value = null
        fieldErrors.value = {}
        conflictState.value = null
        masterKey.value = null
        fieldChoices.value = {}
        confirmPhrase.value = ''
        approvalNote.value = ''
        differencesOnly.value = false
        attemptToken = null
        attemptIdempotencyKey = null
    }

    function findRecordLabel(rowKey: string | null): string | null {
        if (rowKey === null || !preview.value) {
            return null
        }
        return preview.value.records.find((rec) => rec._key === rowKey)?.display_label ?? null
    }

    function selectMaster(rowKey: string): void {
        if (!action.value || isCommitting.value || rowKey === masterKey.value) {
            return
        }
        const previousMaster = masterKey.value
        const prevLabel = findRecordLabel(previousMaster)
        const nextLabel = findRecordLabel(rowKey)
        if (previousMaster !== null && prevLabel !== nextLabel) {
            confirmPhrase.value = ''
        }

        masterKey.value = rowKey

        const strategyByField = new Map(
            (preview.value?.fields ?? []).map((field) => [field.key, field.strategy]),
        )
        const nextChoices: Record<string, MergeFieldChoicePayload> = {}
        for (const [fieldKey, choice] of Object.entries(fieldChoices.value)) {
            const strategy = strategyByField.get(fieldKey)
            if (
                strategy === 'pick' &&
                !userOverriddenFields.has(fieldKey) &&
                choice.source === 'row' &&
                choice.row_key === previousMaster
            ) {
                nextChoices[fieldKey] = { source: 'row', row_key: rowKey }
            } else {
                nextChoices[fieldKey] = choice
            }
        }
        fieldChoices.value = nextChoices
        commitError.value = null
        conflictState.value = null
        scheduleDebouncedPreview()
    }

    function updateFieldChoice(fieldKey: string, choice: MergeFieldChoicePayload): void {
        if (!action.value || isCommitting.value || !isSafeFieldKey(fieldKey)) {
            return
        }
        userOverriddenFields.add(fieldKey)
        fieldChoices.value = {
            ...fieldChoices.value,
            [fieldKey]: choice,
        }
        if (fieldKey in fieldErrors.value) {
            const nextErrors = { ...fieldErrors.value }
            delete nextErrors[fieldKey]
            fieldErrors.value = nextErrors
        }
        commitError.value = null
        conflictState.value = null
        scheduleDebouncedPreview()
    }

    function pickFieldFromRow(fieldKey: string, rowKey: string): void {
        updateFieldChoice(fieldKey, { source: 'row', row_key: rowKey })
    }

    function useFieldStrategy(fieldKey: string): void {
        updateFieldChoice(fieldKey, { source: 'strategy' })
    }

    function setCustomFieldValue(fieldKey: string, value: unknown): void {
        updateFieldChoice(fieldKey, { source: 'custom', value })
    }

    function setConfirmPhrase(value: string): void {
        confirmPhrase.value = value
        if ('confirm_phrase' in fieldErrors.value) {
            const nextErrors = { ...fieldErrors.value }
            delete nextErrors['confirm_phrase']
            fieldErrors.value = nextErrors
        }
    }

    function setApprovalNote(value: string): void {
        approvalNote.value = value
    }

    function setDifferencesOnly(value: boolean): void {
        differencesOnly.value = value
    }

    async function refreshPreviewNow(): Promise<MergeRecordsPreviewResponse | null> {
        if (!action.value || isCommitting.value) {
            return null
        }
        conflictState.value = null
        commitError.value = null
        return await executePreview(masterKey.value !== null || Object.keys(fieldChoices.value).length > 0)
    }

    function resolveConflictErrorMessage(err: TableHttpError): string {
        const trimmed = err.message.trim()
        if (trimmed !== '' && !/^HTTP \d+$/.test(trimmed)) {
            return trimmed
        }
        const i18nKey =
            err.code !== null && err.code in CONFLICT_MESSAGE_KEYS
                ? CONFLICT_MESSAGE_KEYS[err.code]!
                : 'merge.errors.version_conflict'
        return translate(options.schema.value, options.pluginTranslator, i18nKey)
    }

    function normalizeMergeValidationErrors(
        rawErrors: Record<string, string[]>,
    ): Record<string, string[]> {
        const normalized: Record<string, string[]> = {}
        for (const [key, messages] of Object.entries(rawErrors)) {
            if (key.startsWith('input.field_choices.')) {
                const fieldKey = key.slice('input.field_choices.'.length)
                if (isSafeFieldKey(fieldKey)) {
                    normalized[fieldKey] = messages
                }
                continue
            }
            if (key === 'input.confirm_phrase' || key === 'confirm_phrase') {
                normalized['confirm_phrase'] = messages
                continue
            }
            const cleanKey = stripErrorKeyPrefix(key, ['input.'])
            if (isSafeFieldKey(cleanKey)) {
                normalized[cleanKey] = messages
            }
        }
        return normalized
    }

    async function commitMerge(): Promise<ActionResult | null> {
        const currentAction = action.value
        const currentPreview = preview.value
        if (
            !currentAction ||
            !currentPreview ||
            !currentPreview.can_commit ||
            previewError.value !== null ||
            conflictState.value !== null ||
            isCommitting.value ||
            isLoadingPreview.value
        ) {
            return null
        }

        const phrase = dangerConfirmPhrase.value
        if (phrase !== null && confirmPhrase.value.trim() !== phrase) {
            const msg = translate(
                options.schema.value,
                options.pluginTranslator,
                'merge.errors.confirm_phrase_mismatch',
            )
            fieldErrors.value = {
                ...fieldErrors.value,
                confirm_phrase: [msg],
            }
            commitError.value = msg
            return null
        }

        const actionEndpoint = options.endpoints.value.action
        if (!actionEndpoint) {
            commitError.value = translate(
                options.schema.value,
                options.pluginTranslator,
                'merge.errors.commit_failed',
            )
            return null
        }

        if (attemptToken !== currentPreview.merge_token || attemptIdempotencyKey === null) {
            attemptToken = currentPreview.merge_token
            attemptIdempotencyKey = generateIdempotencyKey()
        }

        const commitVersions: Record<string, string | null> = {}
        for (const rec of currentPreview.records) {
            commitVersions[rec._key] = rec._version
        }

        const input: Record<string, unknown> = {
            merge_token: currentPreview.merge_token,
            master_key: masterKey.value ?? currentPreview.master_key,
            field_choices: { ...fieldChoices.value },
            row_versions: commitVersions,
        }
        if (phrase !== null) {
            input['confirm_phrase'] = confirmPhrase.value.trim()
        }
        const trimmedNote = approvalNote.value.trim()
        if (currentPreview.requires_approval && trimmedNote !== '') {
            input['approval_note'] = trimmedNote
        }

        const keys =
            selectedRows.value.length > 0
                ? selectedRows.value.map((row) => row._key)
                : currentPreview.records.map((rec) => rec._key)

        const payload: ActionExecutionPayload = {
            scope: 'bulk',
            action: currentAction.key,
            select_all_matching: false,
            keys,
            excluded_keys: [],
            input,
        }

        isCommitting.value = true
        commitError.value = null
        fieldErrors.value = {}

        try {
            const response = await options.transport.executeAction(actionEndpoint, payload, {
                idempotencyKey: attemptIdempotencyKey,
            })

            if ('mode' in response) {
                return null
            }

            if (response.clear_selection) {
                options.clearSelection()
            }

            if (response.refresh === 'table') {
                await options.connection.refresh({ forceWriteConnection: true })
            } else if (response.refresh === 'row' && response.row) {
                options.connection.patchRow(
                    response.row._key,
                    response.row as TableRow<TCells>,
                )
            }

            if (response.message) {
                const tone: ActionToastTone =
                    response.status === 'info'
                        ? 'info'
                        : response.status === 'warning'
                          ? 'warning'
                          : 'success'
                options.pushActionToast?.(response.message, tone)
            }

            options.onActionResult?.(response)
            isCommitting.value = false
            close()
            return response
        } catch (err) {
            if (err instanceof TableHttpError) {
                if (err.status === 409) {
                    const freshRows = err.payload?.rows
                    if (Array.isArray(freshRows)) {
                        for (const freshRow of freshRows) {
                            trackedRowVersions.set(freshRow._key, freshRow._version ?? null)
                        }
                    }
                    conflictState.value = {
                        code: err.code ?? 'merge_version_conflict',
                        message: resolveConflictErrorMessage(err),
                        conflictKeys: err.payload?.conflict_keys ?? [],
                        ...(freshRows !== undefined ? { rows: freshRows } : {}),
                        ...(err.payload?.locks !== undefined ? { locks: err.payload.locks } : {}),
                    }
                    return null
                }

                if (err.status === 422) {
                    const normalized = normalizeMergeValidationErrors(err.errors)
                    fieldErrors.value = normalized
                    const firstFieldMessage = Object.values(normalized).flat()[0]
                    commitError.value =
                        (err.message.trim() !== '' && !/^HTTP \d+$/.test(err.message.trim())
                            ? err.message
                            : null) ??
                        firstFieldMessage ??
                        translate(
                            options.schema.value,
                            options.pluginTranslator,
                            err.code === 'merge_blocked'
                                ? 'merge.errors.blocked'
                                : 'merge.errors.commit_failed',
                        )
                    return null
                }
            }

            const errorObj = err instanceof Error ? err : new Error(String(err))
            commitError.value =
                errorObj.message ||
                translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'merge.errors.commit_failed',
                )
            options.onError?.(errorObj)
            return null
        } finally {
            isCommitting.value = false
        }
    }

    return {
        isOpen,
        action: action as Readonly<Ref<ModalActionSchema | null>>,
        selectedRows: selectedRows as Readonly<Ref<readonly TableRow<TCells>[]>>,
        preview: preview as Readonly<Ref<MergeRecordsPreviewResponse | null>>,
        isLoadingPreview: isLoadingPreview as Readonly<Ref<boolean>>,
        isCommitting: isCommitting as Readonly<Ref<boolean>>,
        previewError: previewError as Readonly<Ref<string | null>>,
        commitError: commitError as Readonly<Ref<string | null>>,
        fieldErrors: fieldErrors as Readonly<Ref<Record<string, string[]>>>,
        conflictState: conflictState as Readonly<Ref<MergeConflictState | null>>,
        masterKey: masterKey as Readonly<Ref<string | null>>,
        fieldChoices: fieldChoices as Readonly<Ref<Record<string, MergeFieldChoicePayload>>>,
        confirmPhrase,
        approvalNote,
        differencesOnly,
        modalState,
        dangerConfirmPhrase,
        canSubmitCommit,
        open,
        close,
        selectMaster,
        pickFieldFromRow,
        useFieldStrategy,
        setCustomFieldValue,
        setConfirmPhrase,
        setApprovalNote,
        setDifferencesOnly,
        refreshPreviewNow,
        commitMerge,
    }
}

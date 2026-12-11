import { computed, getCurrentScope, onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { TableHttpError, buildRowHistoryUrl, generateIdempotencyKey } from '../transports/types'
import { isAbortError } from '../utils/http'
import type {
    ChangeHistoryFilterState,
    TabulaTranslator,
    UseChangeHistoryReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TableHttpClient } from '../types/transport'
import type {
    ChangeHistoryEntryPayload,
    ChangeHistoryEventType,
    ChangeHistoryListResponse,
    ChangeHistoryRevertRequestPayload,
    ChangeHistoryRevertResponse,
    ChangeHistorySnapshotResponse,
    RowLockInfo,
    TableEndpoints,
    TableRow,
} from '../types/wire'

export interface UseChangeHistoryOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema> | Readonly<Ref<TableSchema>>
    endpoints: ComputedRef<TableEndpoints> | Readonly<Ref<TableEndpoints>>
    httpClient: TableHttpClient
    rows?: ComputedRef<readonly TableRow<TCells>[]> | Readonly<Ref<readonly TableRow<TCells>[]>> | undefined
    patchRows?: ((rows: readonly TableRow<TCells>[]) => void) | undefined
    perPageOverride?: number | undefined
    translator?: TabulaTranslator | undefined
    onError?: ((error: Error) => void) | undefined
}

const DEFAULT_FILTERS: ChangeHistoryFilterState = {
    column: null,
    actorId: null,
    event: null,
    from: null,
    to: null,
}

function resolveErrorMessage(
    err: unknown,
    schema?: TableSchema | null,
    translator?: TabulaTranslator,
): string {
    if (err instanceof TableHttpError) {
        const firstFieldError = Object.values(err.errors)
            .flat()
            .find((msg) => typeof msg === 'string' && msg.trim() !== '')
        return firstFieldError ?? resolveHttpErrorMessage(err, schema, translator, 'errors.generic')
    }
    return resolveHttpErrorMessage(err, schema, translator, 'errors.generic')
}

export function useChangeHistory<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseChangeHistoryOptions<TCells>): UseChangeHistoryReturn<TCells> {
    const activeRowKey = shallowRef<string | null>(null)
    const entries = shallowRef<readonly ChangeHistoryEntryPayload[]>([])
    const heading = shallowRef<string | null>(null)
    const rowVersion = shallowRef<string | null>(null)
    const isLoading = shallowRef(false)
    const isLoadingMore = shallowRef(false)
    const isReverting = shallowRef(false)
    const error = shallowRef<string | null>(null)
    const nextCursor = shallowRef<string | null>(null)
    const hasMore = shallowRef(false)
    const filters = shallowRef<ChangeHistoryFilterState>({ ...DEFAULT_FILTERS })
    const availableActors = shallowRef<readonly { id: string; label: string }[]>([])
    const availableEvents = shallowRef<readonly ChangeHistoryEventType[]>([])
    const loadedPermissions = shallowRef<{
        can_revert_field: boolean
        can_restore_version: boolean
    } | null>(null)
    const activeSnapshot = shallowRef<ChangeHistorySnapshotResponse | null>(null)
    const isLoadingSnapshot = shallowRef(false)
    const snapshotError = shallowRef<string | null>(null)
    const conflictMessage = shallowRef<string | null>(null)
    const lockedBy = shallowRef<RowLockInfo | null>(null)
    const revertError = shallowRef<string | null>(null)
    const revertFieldErrors = shallowRef<Record<string, string[]>>({})
    const statusAnnouncement = shallowRef('')

    let listController: AbortController | null = null
    let snapshotController: AbortController | null = null
    let revertController: AbortController | null = null
    let listSeq = 0
    let snapshotSeq = 0
    let revertSeq = 0

    const isEnabled = computed<boolean>(
        () =>
            options.schema.value.capabilities.change_history !== false &&
            options.schema.value.change_history?.enabled === true &&
            Boolean(options.endpoints.value.row_history),
    )

    const canRevertField = computed<boolean>(() => {
        if (!isEnabled.value || !options.endpoints.value.row_history_revert) {
            return false
        }
        const schemaPerm = options.schema.value.change_history?.can_revert_field ?? false
        if (loadedPermissions.value !== null) {
            return schemaPerm && loadedPermissions.value.can_revert_field
        }
        return schemaPerm
    })

    const canRestoreVersion = computed<boolean>(() => {
        if (!isEnabled.value || !options.endpoints.value.row_history_revert) {
            return false
        }
        const schemaPerm = options.schema.value.change_history?.can_restore_version ?? false
        if (loadedPermissions.value !== null) {
            return schemaPerm && loadedPermissions.value.can_restore_version
        }
        return schemaPerm
    })

    function abortList(): void {
        listSeq++
        if (listController !== null) {
            listController.abort()
            listController = null
        }
    }

    function abortSnapshot(): void {
        snapshotSeq++
        if (snapshotController !== null) {
            snapshotController.abort()
            snapshotController = null
        }
    }

    function abortRevert(): void {
        revertSeq++
        if (revertController !== null) {
            revertController.abort()
            revertController = null
        }
    }

    function clearRevertFeedback(): void {
        conflictMessage.value = null
        lockedBy.value = null
        revertError.value = null
        revertFieldErrors.value = {}
    }

    function clearPointInTimeDiff(): void {
        abortSnapshot()
        activeSnapshot.value = null
        snapshotError.value = null
        isLoadingSnapshot.value = false
    }

    function resolveRowVersion(rowKey: string): string | null {
        if (rowVersion.value !== null) {
            return rowVersion.value
        }
        const matched = options.rows?.value.find((row) => row._key === rowKey)
        return matched?._version ?? null
    }

    async function fetchPage(
        rowKey: string,
        cursor: string | null,
        append: boolean,
    ): Promise<void> {
        const template = options.endpoints.value.row_history
        if (!isEnabled.value || !template) {
            return
        }

        abortList()
        const controller = new AbortController()
        listController = controller
        const seq = ++listSeq

        if (append) {
            isLoadingMore.value = true
        } else {
            isLoading.value = true
        }
        error.value = null

        const currentFilters = filters.value
        const perPage = options.perPageOverride ?? options.schema.value.change_history?.per_page
        const url = buildRowHistoryUrl(template, rowKey, {
            column: currentFilters.column,
            actor: currentFilters.actorId,
            event: currentFilters.event,
            from: currentFilters.from,
            to: currentFilters.to,
            cursor,
            per_page: perPage,
        })

        try {
            const response = await options.httpClient.request<ChangeHistoryListResponse>({
                url,
                method: 'GET',
                signal: controller.signal,
            })

            if (seq !== listSeq || controller.signal.aborted) {
                return
            }

            const data = response.data
            if (append) {
                const seen = new Set(entries.value.map((entry) => entry.id))
                const next = data.entries.filter((entry) => !seen.has(entry.id))
                entries.value = [...entries.value, ...next]
            } else {
                entries.value = data.entries
            }

            heading.value = data.heading ?? null
            rowVersion.value = data.version ?? null
            nextCursor.value = data.next_cursor ?? null
            hasMore.value = Boolean(data.has_more)
            availableActors.value = data.available_actors ?? []
            availableEvents.value = data.available_events ?? []
            loadedPermissions.value = data.permissions ?? null
        } catch (err) {
            if (seq !== listSeq || controller.signal.aborted || isAbortError(err)) {
                return
            }
            const message = resolveErrorMessage(err, options.schema.value, options.translator)
            error.value = message
            statusAnnouncement.value = message
            options.onError?.(err instanceof Error ? err : new Error(message))
        } finally {
            if (seq === listSeq) {
                isLoading.value = false
                isLoadingMore.value = false
                if (listController === controller) {
                    listController = null
                }
            }
        }
    }

    async function loadForRowInternal(
        rowKey: string,
        resetFiltersFlag: boolean,
        preserveFeedback: boolean,
    ): Promise<void> {
        if (!isEnabled.value || rowKey === '') {
            return
        }

        const isRowSwitch = activeRowKey.value !== rowKey
        if (isRowSwitch) {
            abortRevert()
            isReverting.value = false
        }
        if (isRowSwitch || resetFiltersFlag) {
            clearPointInTimeDiff()
            entries.value = []
            heading.value = null
            nextCursor.value = null
            hasMore.value = false
            loadedPermissions.value = null
            availableActors.value = []
            availableEvents.value = []
            const matched = options.rows?.value.find((row) => row._key === rowKey)
            rowVersion.value = matched?._version ?? null
            if (resetFiltersFlag) {
                filters.value = { ...DEFAULT_FILTERS }
            }
        }

        if (!preserveFeedback) {
            clearRevertFeedback()
        }

        activeRowKey.value = rowKey
        await fetchPage(rowKey, null, false)
    }

    async function loadForRow(rowKey: string, resetFiltersFlag = false): Promise<void> {
        await loadForRowInternal(rowKey, resetFiltersFlag, false)
    }

    async function openDrawer(rowKey: string): Promise<void> {
        if (!isEnabled.value || rowKey === '') {
            return
        }
        await loadForRowInternal(rowKey, true, false)
    }

    function closeDrawer(): void {
        abortList()
        abortSnapshot()
        abortRevert()
        activeRowKey.value = null
        entries.value = []
        heading.value = null
        rowVersion.value = null
        isLoading.value = false
        isLoadingMore.value = false
        isReverting.value = false
        error.value = null
        nextCursor.value = null
        hasMore.value = false
        filters.value = { ...DEFAULT_FILTERS }
        availableActors.value = []
        availableEvents.value = []
        loadedPermissions.value = null
        activeSnapshot.value = null
        isLoadingSnapshot.value = false
        snapshotError.value = null
        clearRevertFeedback()
    }

    async function loadMore(): Promise<void> {
        if (
            !isEnabled.value ||
            !activeRowKey.value ||
            !hasMore.value ||
            !nextCursor.value ||
            isLoading.value ||
            isLoadingMore.value
        ) {
            return
        }
        await fetchPage(activeRowKey.value, nextCursor.value, true)
    }

    async function setFilter(patch: Partial<ChangeHistoryFilterState>): Promise<void> {
        filters.value = {
            ...filters.value,
            ...patch,
        }
        if (!isEnabled.value || !activeRowKey.value) {
            return
        }
        await loadForRow(activeRowKey.value, false)
    }

    async function resetFilters(): Promise<void> {
        filters.value = { ...DEFAULT_FILTERS }
        if (!isEnabled.value || !activeRowKey.value) {
            return
        }
        await loadForRow(activeRowKey.value, false)
    }

    async function loadPointInTimeDiff(
        entryId: string,
        compareEntryId: string | null = null,
    ): Promise<void> {
        const snapshotTemplate = options.endpoints.value.row_history_snapshot
        const rowKey = activeRowKey.value
        if (
            !isEnabled.value ||
            options.schema.value.change_history?.point_in_time_diff === false ||
            !snapshotTemplate ||
            !rowKey
        ) {
            return
        }

        abortSnapshot()
        const controller = new AbortController()
        snapshotController = controller
        const seq = ++snapshotSeq

        isLoadingSnapshot.value = true
        snapshotError.value = null

        const url = buildRowHistoryUrl(snapshotTemplate, rowKey, {
            entry_id: entryId,
            compare_entry_id: compareEntryId,
        })

        try {
            const response = await options.httpClient.request<ChangeHistorySnapshotResponse>({
                url,
                method: 'GET',
                signal: controller.signal,
            })

            if (seq !== snapshotSeq || controller.signal.aborted) {
                return
            }

            activeSnapshot.value = response.data
            if (response.data.version !== undefined) {
                rowVersion.value = response.data.version
            }
            statusAnnouncement.value = translate(
                options.schema.value,
                options.translator,
                'history.snapshot_heading',
            )
        } catch (err) {
            if (seq !== snapshotSeq || controller.signal.aborted || isAbortError(err)) {
                return
            }
            const message = resolveErrorMessage(err, options.schema.value, options.translator)
            snapshotError.value = message
            statusAnnouncement.value = message
            options.onError?.(err instanceof Error ? err : new Error(message))
        } finally {
            if (seq === snapshotSeq) {
                isLoadingSnapshot.value = false
                if (snapshotController === controller) {
                    snapshotController = null
                }
            }
        }
    }

    async function submitRevert(
        payload: ChangeHistoryRevertRequestPayload,
    ): Promise<ChangeHistoryRevertResponse<TCells>> {
        const rowKey = activeRowKey.value
        const revertTemplate = options.endpoints.value.row_history_revert
        if (!isEnabled.value || !rowKey || !revertTemplate) {
            throw new Error('Change history revert endpoint is not available.')
        }

        abortRevert()
        const controller = new AbortController()
        revertController = controller
        const seq = ++revertSeq

        isReverting.value = true
        clearRevertFeedback()

        const url = buildRowHistoryUrl(revertTemplate, rowKey)
        const isStaleOrSwitched = (): boolean =>
            seq !== revertSeq || controller.signal.aborted || activeRowKey.value !== rowKey

        try {
            const response = await options.httpClient.request<ChangeHistoryRevertResponse<TCells>>({
                url,
                method: 'POST',
                body: payload,
                idempotencyKey: generateIdempotencyKey(),
                signal: controller.signal,
            })

            const data = response.data
            if (data.row) {
                options.patchRows?.([data.row])
            }

            if (isStaleOrSwitched()) {
                return data
            }

            if (data.row?._version !== undefined) {
                rowVersion.value = data.row._version
            }

            if (data.status === 'reverted') {
                if (data.entry) {
                    const entry = data.entry
                    entries.value = [entry, ...entries.value.filter((item) => item.id !== entry.id)]
                }
                clearPointInTimeDiff()
                statusAnnouncement.value =
                    data.message ||
                    translate(
                        options.schema.value,
                        options.translator,
                        payload.mode === 'snapshot'
                            ? 'history.restored_success'
                            : 'history.reverted_success',
                        payload.field !== undefined ? { field: payload.field } : undefined,
                    )
            } else {
                statusAnnouncement.value =
                    data.message ||
                    translate(
                        options.schema.value,
                        options.translator,
                        'history.revert_queued_approval',
                    )
            }

            return data
        } catch (err) {
            const freshRow =
                err instanceof TableHttpError && err.status === 409 && !isAbortError(err)
                    ? (err.payload?.row as TableRow<TCells> | undefined)
                    : undefined

            if (freshRow) {
                options.patchRows?.([freshRow])
            }

            if (isStaleOrSwitched() || isAbortError(err)) {
                throw err
            }

            const errObj = err instanceof Error ? err : new Error(String(err))

            if (err instanceof TableHttpError) {
                if (err.status === 409) {
                    clearPointInTimeDiff()
                    if (freshRow?._version !== undefined) {
                        rowVersion.value = freshRow._version
                    }
                    try {
                        await loadForRowInternal(rowKey, false, true)
                    } catch {
                        // Preserve primary 409 conflict notice even if refresh fails.
                    }
                    if (isStaleOrSwitched()) {
                        throw err
                    }
                    conflictMessage.value = err.message
                    revertError.value = err.message
                    statusAnnouncement.value = err.message
                } else if (err.status === 423 || err.isRowLocked) {
                    lockedBy.value = err.payload?.locked_by ?? null
                    revertError.value = err.message
                    statusAnnouncement.value = err.message
                } else if (err.status === 422) {
                    revertFieldErrors.value = { ...err.errors }
                    const msg = resolveErrorMessage(err, options.schema.value, options.translator)
                    revertError.value = msg
                    statusAnnouncement.value = msg
                } else {
                    const msg = resolveHttpErrorMessage(
                        err,
                        options.schema.value,
                        options.translator,
                        'errors.generic',
                    )
                    revertError.value = msg
                    statusAnnouncement.value = msg
                }
            } else {
                const msg = resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.translator,
                    'errors.generic',
                )
                revertError.value = msg
                statusAnnouncement.value = msg
            }

            options.onError?.(errObj)
            throw err
        } finally {
            if (seq === revertSeq) {
                isReverting.value = false
                if (revertController === controller) {
                    revertController = null
                }
            }
        }
    }

    async function revertField(input: {
        entryId: string
        field: string
        target?: 'before' | 'after'
        reason?: string | null
        ticketId?: string | null
    }): Promise<ChangeHistoryRevertResponse<TCells>> {
        if (!canRevertField.value || !activeRowKey.value) {
            throw new Error('Field revert is not permitted.')
        }
        const trimmedReason = input.reason?.trim()
        const trimmedTicket = input.ticketId?.trim()
        return await submitRevert({
            entry_id: input.entryId,
            mode: 'field',
            field: input.field,
            target: input.target ?? 'before',
            version: resolveRowVersion(activeRowKey.value),
            ...(trimmedReason !== undefined && trimmedReason !== ''
                ? { reason: trimmedReason }
                : {}),
            ...(trimmedTicket !== undefined && trimmedTicket !== ''
                ? { ticket_id: trimmedTicket }
                : {}),
        })
    }

    async function restoreSnapshot(input: {
        entryId: string
        fields?: string[]
        reason?: string | null
        ticketId?: string | null
    }): Promise<ChangeHistoryRevertResponse<TCells>> {
        if (!canRestoreVersion.value || !activeRowKey.value) {
            throw new Error('Snapshot restore is not permitted.')
        }
        const trimmedReason = input.reason?.trim()
        const trimmedTicket = input.ticketId?.trim()
        return await submitRevert({
            entry_id: input.entryId,
            mode: 'snapshot',
            ...(input.fields !== undefined && input.fields.length > 0
                ? { fields: input.fields }
                : {}),
            version: resolveRowVersion(activeRowKey.value),
            ...(trimmedReason !== undefined && trimmedReason !== ''
                ? { reason: trimmedReason }
                : {}),
            ...(trimmedTicket !== undefined && trimmedTicket !== ''
                ? { ticket_id: trimmedTicket }
                : {}),
        })
    }

    if (getCurrentScope() !== undefined) {
        onScopeDispose(() => {
            abortList()
            abortSnapshot()
            abortRevert()
        })
    }

    return {
        isEnabled,
        activeRowKey: activeRowKey as Readonly<typeof activeRowKey>,
        entries: entries as Readonly<typeof entries>,
        heading: heading as Readonly<typeof heading>,
        rowVersion: rowVersion as Readonly<typeof rowVersion>,
        isLoading: isLoading as Readonly<typeof isLoading>,
        isLoadingMore: isLoadingMore as Readonly<typeof isLoadingMore>,
        isReverting: isReverting as Readonly<typeof isReverting>,
        error: error as Readonly<typeof error>,
        hasMore: hasMore as Readonly<typeof hasMore>,
        filters: filters as Readonly<typeof filters>,
        availableActors: availableActors as Readonly<typeof availableActors>,
        availableEvents: availableEvents as Readonly<typeof availableEvents>,
        canRevertField,
        canRestoreVersion,
        activeSnapshot: activeSnapshot as Readonly<typeof activeSnapshot>,
        isLoadingSnapshot: isLoadingSnapshot as Readonly<typeof isLoadingSnapshot>,
        snapshotError: snapshotError as Readonly<typeof snapshotError>,
        conflictMessage: conflictMessage as Readonly<typeof conflictMessage>,
        lockedBy: lockedBy as Readonly<typeof lockedBy>,
        revertError: revertError as Readonly<typeof revertError>,
        revertFieldErrors: revertFieldErrors as Readonly<typeof revertFieldErrors>,
        statusAnnouncement: statusAnnouncement as Readonly<typeof statusAnnouncement>,
        openDrawer,
        closeDrawer,
        loadForRow,
        loadMore,
        setFilter,
        resetFilters,
        loadPointInTimeDiff,
        clearPointInTimeDiff,
        clearRevertFeedback,
        revertField,
        restoreSnapshot,
    }
}

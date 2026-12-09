import { computed, onScopeDispose, shallowRef, type Ref } from 'vue'
import { translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import type {
    AiAsyncStatus,
    AiQueryStatus,
    CompareModalOpenOptions,
    LastAppliedAiCompare,
    RowPinningUndoSnapshot,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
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
    AiSummaryRequestPayload,
    AiSummaryResponse,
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

function hasActiveProposalQueryChanges<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    currentProposal: AiQueryProposalResponse<TCells> | null,
    excludedChips: ReadonlySet<string>,
): boolean {
    if (!currentProposal) {
        return false
    }
    const hasPatchFields = Object.values(currentProposal.patch).some((v) => v !== undefined)
    if (!hasPatchFields) {
        return false
    }
    if (currentProposal.applied_chips.length === 0) {
        return true
    }
    return !currentProposal.applied_chips.every((chip) =>
        excludedChips.has(buildProposalChipKey(chip)),
    )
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

        const hasPatchFields = Object.values(currentProposal.patch).some((v) => v !== undefined)
        const hasUnexcludedChips = currentProposal.applied_chips.some(
            (chip) => !excludedChipKeys.value.has(buildProposalChipKey(chip)),
        )
        const shouldBuildQueryPatch =
            canQuery.value &&
            (currentProposal.applied_chips.length > 0
                ? hasUnexcludedChips
                : hasPatchFields ||
                  (mergeMode === 'replace' &&
                      pinPayload === null &&
                      compareProposal === null))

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
                (mergeMode === 'replace' &&
                    pinPayload === null &&
                    compareProposal === null))

        if (!hasQueryChanges && includedPinRows.length === 0 && !hasReadyCompare) {
            return
        }

        const pinSnapshot =
            includedPinRows.length > 0 && options.captureRowPinningSnapshot
                ? options.captureRowPinningSnapshot()
                : null

        previousStateSnapshot.value = hasQueryChanges ? snapshot : null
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
            previousRowPinningSnapshot.value !== null ||
            lastAppliedCompare.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        const pinSnapshot = previousRowPinningSnapshot.value
        if (snapshot === null && pinSnapshot === null) {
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

        previousStateSnapshot.value = null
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

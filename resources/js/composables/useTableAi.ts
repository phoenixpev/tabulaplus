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
    RowDrillDownAppliedSummary,
    RowDrillDownUndoSnapshot,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiApprovalTriageRequestPayload,
    AiApprovalTriageResponse,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
} from '../types/wire'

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
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const previousRowDrillDownSnapshot = shallowRef<RowDrillDownUndoSnapshot<TCells> | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const lastAppliedDrillDownSummary = shallowRef<RowDrillDownAppliedSummary | null>(null)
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

    const triageStatus = shallowRef<AiAsyncStatus>('idle')
    const triage = shallowRef<AiApprovalTriageResponse | null>(null)
    const triageError = shallowRef<string | null>(null)
    const triageErrorDetail = shallowRef<string | null>(null)
    const lastAppliedTriageChipId = shallowRef<string | null>(null)
    const triageHandoffNotice = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let triageController: AbortController | null = null
    let handoffController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let applySeq = 0
    let triageSeq = 0
    let handoffSeq = 0

    const linkedTargetTables = computed<readonly string[]>(
        () => options.getLinkedTargetTables?.() ?? [],
    )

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

    const canRowDrillDown = computed<boolean>(() => {
        const s = options.schema.value
        const cfg = s.ai?.row_drill_down
        if (!cfg?.enabled || !options.endpoints.value.ai_query) {
            return false
        }
        const canDetail = cfg.can_open_detail && s.capabilities.row_expanding
        const canLink =
            cfg.link_bus_mode === 'enabled' ||
            (cfg.link_bus_mode === 'auto' && linkedTargetTables.value.length > 0)
        return canDetail || canLink
    })

    const canOpenAssistant = computed<boolean>(
        () => canQuery.value || canRowDrillDown.value,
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

    const canTriageApprovals = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.approval_triage &&
                s.capabilities.ai_approval_triage &&
                options.endpoints.value.ai_approval_triage,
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

    function abortTriageRequest(): void {
        triageSeq++
        if (triageController !== null) {
            triageController.abort()
            triageController = null
        }
    }

    function abortHandoffRequest(): void {
        handoffSeq++
        if (handoffController !== null) {
            handoffController.abort()
            handoffController = null
        }
    }

    function commitAppliedAiPatch(
        patch: AiQueryPatch,
        applyOptions: {
            excluded: ReadonlySet<string>
            mergeMode: 'merge' | 'replace'
            explanation: string | null
            triageChipId: string | null
        },
    ): void {
        applySeq++
        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        const appliedPatch = buildAppliedPatch(
            patch,
            snapshot,
            applyOptions.excluded,
            applyOptions.mergeMode,
            options.schema.value.default_sort,
            defaultTab,
        )

        previousStateSnapshot.value = snapshot
        previousRowDrillDownSnapshot.value = null
        lastAppliedExplanation.value = applyOptions.explanation
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = applyOptions.triageChipId
        triageHandoffNotice.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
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

        const linkedTables = linkedTargetTables.value.slice(0, 10)
        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(canRowDrillDown.value && linkedTables.length > 0
                ? { linked_tables: linkedTables }
                : {}),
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

    async function applyAiProposal(): Promise<void> {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        const hasPatchEntries = Object.values(currentProposal.patch).some(
            (val) => val !== undefined,
        )
        const hasQueryChanges =
            currentProposal.applied_chips.length > 0
                ? currentProposal.applied_chips.some(
                      (chip) => !excludedChipKeys.value.has(buildProposalChipKey(chip)),
                  )
                : hasPatchEntries

        const drillDownProposal = currentProposal.row_drill_down ?? null
        const drillDownTarget =
            drillDownProposal?.matched && drillDownProposal.target
                ? drillDownProposal.target
                : null

        if (!hasQueryChanges && drillDownTarget === null) {
            return
        }

        const currentSeq = ++applySeq
        const currentState = options.queryState.value
        const snapshot = hasQueryChanges ? cloneQueryState(currentState) : null
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        const appliedPatch = snapshot
            ? buildAppliedPatch(
                  currentProposal.patch,
                  snapshot,
                  excludedChipKeys.value,
                  mergeMode,
                  options.schema.value.default_sort,
                  defaultTab,
              )
            : null

        const drillDownSnapshot =
            drillDownTarget !== null
                ? (options.captureRowDrillDownSnapshot?.() ?? null)
                : null

        const initialLinkedLabels = drillDownTarget
            ? drillDownTarget.linked_tables.map((entry) => entry.label)
            : []

        previousStateSnapshot.value = snapshot
        previousRowDrillDownSnapshot.value = drillDownSnapshot
        lastAppliedExplanation.value = currentProposal.explanation
        lastAppliedDrillDownSummary.value =
            drillDownTarget !== null && drillDownProposal !== null
                ? {
                      action: drillDownProposal.rule.action,
                      primaryLabel: drillDownTarget.primary_label,
                      openedMode:
                          drillDownProposal.rule.action === 'focus_link_bus'
                              ? null
                              : drillDownTarget.presentation,
                      openedViaFallbackDrawer: false,
                      detailTabLabel: drillDownTarget.detail_tab_label,
                      subTableLabel: drillDownTarget.sub_table_label,
                      linkedTargets: initialLinkedLabels,
                  }
                : null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        if (appliedPatch !== null) {
            options.applyQueryState(appliedPatch)
        }

        if (drillDownTarget !== null && drillDownProposal !== null && options.executeRowDrillDown) {
            const result = await options.executeRowDrillDown({
                action: drillDownProposal.rule.action,
                rowKey: drillDownTarget.key,
                row: drillDownTarget.row,
                presentation: drillDownTarget.presentation,
                detailTab: drillDownTarget.detail_tab,
                subTableKey: drillDownTarget.sub_table_key,
            })

            if (applySeq === currentSeq && queryStatus.value === 'applied') {
                const labelByKey = new Map(
                    drillDownTarget.linked_tables.map((entry) => [entry.key, entry.label]),
                )
                const resolvedLinkedTargets =
                    result.linkedTargets.length > 0
                        ? result.linkedTargets.map((key) => labelByKey.get(key) ?? key)
                        : initialLinkedLabels

                lastAppliedDrillDownSummary.value = {
                    action: drillDownProposal.rule.action,
                    primaryLabel: drillDownTarget.primary_label,
                    openedMode: result.openedMode,
                    openedViaFallbackDrawer: result.openedViaFallbackDrawer,
                    detailTabLabel: drillDownTarget.detail_tab_label,
                    subTableLabel: drillDownTarget.sub_table_label,
                    linkedTargets: resolvedLinkedTargets,
                }
            }
        }
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value =
            previousStateSnapshot.value !== null || previousRowDrillDownSnapshot.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        const drillDownSnapshot = previousRowDrillDownSnapshot.value
        if (!snapshot && !drillDownSnapshot) {
            return
        }

        applySeq++

        let restored: TableQueryState | null = null
        if (snapshot) {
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
        previousRowDrillDownSnapshot.value = null
        lastAppliedExplanation.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'idle'

        if (drillDownSnapshot) {
            options.restoreRowDrillDownSnapshot?.(drillDownSnapshot)
        }
        if (restored) {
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

    async function requestApprovalTriage(
        rawPrompt?: string | null,
        requestOptions?: { forceRefresh?: boolean | undefined },
    ): Promise<AiApprovalTriageResponse | null> {
        const endpoint = options.endpoints.value.ai_approval_triage
        if (!canTriageApprovals.value || !endpoint) {
            return null
        }

        abortTriageRequest()
        const seq = triageSeq
        const controller = new AbortController()
        triageController = controller

        triageStatus.value = 'loading'
        triageError.value = null
        triageErrorDetail.value = null
        triageHandoffNotice.value = null

        const trimmed = typeof rawPrompt === 'string' ? rawPrompt.trim() : ''
        const body: AiApprovalTriageRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmed !== '' ? { prompt: trimmed } : {}),
            ...(requestOptions?.forceRefresh ? { force_refresh: true } : {}),
        }

        try {
            const response = await options.httpClient.request<AiApprovalTriageResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== triageSeq || controller.signal.aborted) {
                return null
            }

            triageController = null
            triage.value = response.data
            triageError.value = null
            triageErrorDetail.value = null
            triageStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== triageSeq || controller.signal.aborted) {
                return null
            }

            triageController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            triageError.value = primaryMessage
            triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            triageStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyApprovalTriageChip(chip: AiApprovalFilterChip): void {
        commitAppliedAiPatch(chip.patch, {
            excluded: new Set(),
            mergeMode: chip.merge_mode,
            explanation: chip.label,
            triageChipId: chip.id,
        })
    }

    async function handoffApprovalTriageToBulkReview(
        handoff: AiApprovalReviewHandoff,
    ): Promise<void> {
        if (handoff.mode === 'feat14_confirm_modal') {
            if (options.requestActionProposalFromTriage) {
                triageError.value = null
                triageErrorDetail.value = null
                try {
                    await options.requestActionProposalFromTriage(handoff)
                    triageHandoffNotice.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.triage_handoff_modal_notice',
                        { action: handoff.action_label },
                    )
                } catch (err) {
                    if (isAbortError(err)) {
                        return
                    }
                    const errObj = err instanceof Error ? err : new Error(String(err))
                    const primaryMessage = formatAiError(err)
                    triageError.value = primaryMessage
                    triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
                    options.onError?.(errObj)
                }
                return
            }

            const rawEndpoints = options.endpoints.value as unknown as Record<string, unknown>
            const proposeEndpoint =
                typeof rawEndpoints['ai_action_propose'] === 'string' &&
                rawEndpoints['ai_action_propose'].trim() !== ''
                    ? rawEndpoints['ai_action_propose'].trim()
                    : null

            if (proposeEndpoint !== null) {
                abortHandoffRequest()
                const seq = handoffSeq
                const controller = new AbortController()
                handoffController = controller
                triageError.value = null
                triageErrorDetail.value = null

                try {
                    await options.httpClient.request({
                        url: proposeEndpoint,
                        method: 'POST',
                        body: {
                            triage_handoff_token: handoff.triage_handoff_token,
                            target_query: handoff.target_query,
                        },
                        signal: controller.signal,
                    })

                    if (seq !== handoffSeq || controller.signal.aborted) {
                        return
                    }

                    handoffController = null
                    triageHandoffNotice.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.triage_handoff_modal_notice',
                        { action: handoff.action_label },
                    )
                } catch (err) {
                    if (isAbortError(err) || seq !== handoffSeq || controller.signal.aborted) {
                        return
                    }
                    handoffController = null
                    const errObj = err instanceof Error ? err : new Error(String(err))
                    const primaryMessage = formatAiError(err)
                    triageError.value = primaryMessage
                    triageErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
                    options.onError?.(errObj)
                }
                return
            }
        }

        commitAppliedAiPatch(handoff.target_query, {
            excluded: new Set(),
            mergeMode: 'merge',
            explanation: handoff.cta_label,
            triageChipId: null,
        })
        triageError.value = null
        triageErrorDetail.value = null
        triageHandoffNotice.value = translate(
            options.schema.value,
            options.pluginTranslator,
            'ai.triage_handoff_filter_notice',
            { action: handoff.action_label },
        )
    }

    function clearApprovalTriage(): void {
        abortTriageRequest()
        abortHandoffRequest()
        triage.value = null
        triageError.value = null
        triageErrorDetail.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        triageStatus.value = 'idle'
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortTriageRequest()
        abortHandoffRequest()

        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null ||
                        previousRowDrillDownSnapshot.value !== null
                      ? 'applied'
                      : 'idle'
        }
        if (summaryStatus.value === 'loading') {
            summaryStatus.value = summary.value !== null ? 'ready' : 'idle'
        }
        if (importAssistStatus.value === 'loading') {
            importAssistStatus.value = importAssist.value !== null ? 'ready' : 'idle'
        }
        if (triageStatus.value === 'loading') {
            triageStatus.value = triage.value !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canRowDrillDown,
        canOpenAssistant,
        canSummarize,
        canImportAssist,
        canTriageApprovals,
        linkedTargetTables,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse<TCells> | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        previousRowDrillDownSnapshot: previousRowDrillDownSnapshot as Readonly<
            Ref<RowDrillDownUndoSnapshot<TCells> | null>
        >,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        lastAppliedDrillDownSummary: lastAppliedDrillDownSummary as Readonly<
            Ref<RowDrillDownAppliedSummary | null>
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
        triageStatus: triageStatus as Readonly<Ref<AiAsyncStatus>>,
        triage: triage as Readonly<Ref<AiApprovalTriageResponse | null>>,
        triageError: triageError as Readonly<Ref<string | null>>,
        triageErrorDetail: triageErrorDetail as Readonly<Ref<string | null>>,
        lastAppliedTriageChipId: lastAppliedTriageChipId as Readonly<Ref<string | null>>,
        triageHandoffNotice: triageHandoffNotice as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        applyAiProposal,
        discardAiProposal,
        undoLastAiQuery,
        requestAiSummary,
        clearAiSummary,
        requestAiImportAssist,
        applyAiImportSuggestions,
        requestApprovalTriage,
        applyApprovalTriageChip,
        handoffApprovalTriageToBulkReview,
        clearApprovalTriage,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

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
    AiConversationTurnEntry,
    AiQueryStatus,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiConversationTurnWire,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiOutlierInvestigationCard,
    AiOutlierInvestigationRequestPayload,
    AiOutlierInvestigationResponse,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiWhatIfRequestPayload,
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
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

function buildEffectiveAiPatch(
    patch: AiQueryPatch,
    excluded: ReadonlySet<string>,
): AiQueryPatch {
    const effective: AiQueryPatch = {}

    if (patch.search !== undefined && !excluded.has('search:search')) {
        effective.search = patch.search
    }

    if (patch.filters !== undefined) {
        const keptFilters: Record<string, FilterValue> = {}
        for (const [key, value] of Object.entries(patch.filters)) {
            if (!excluded.has(`filter:${key}`)) {
                keptFilters[key] = value
            }
        }
        if (Object.keys(keptFilters).length > 0) {
            effective.filters = keptFilters
        }
    }

    if (patch.sort !== undefined) {
        const keptSorts = patch.sort.filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0 || patch.sort.length === 0) {
            effective.sort = keptSorts.map((clause) => ({ ...clause }))
        }
    }

    if (patch.tab !== undefined) {
        const isExcluded = patch.tab !== null && excluded.has(`tab:${patch.tab}`)
        if (!isExcluded) {
            effective.tab = patch.tab
        }
    }

    if (patch.filter_presets !== undefined) {
        const keptPresets = patch.filter_presets.filter(
            (presetKey) => !excluded.has(`preset:${presetKey}`),
        )
        if (keptPresets.length > 0 || patch.filter_presets.length === 0) {
            effective.filter_presets = keptPresets
        }
    }

    if (patch.group_by !== undefined) {
        const isExcluded =
            patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`)
        if (!isExcluded) {
            effective.group_by = patch.group_by
        }
    }

    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        effective.mode = patch.mode
    }

    if (patch.per_page !== undefined) {
        effective.per_page = patch.per_page
    }

    if (!excluded.has('date_window:date_window')) {
        if (patch.date_start !== undefined) {
            effective.date_start = patch.date_start
        }
        if (patch.date_end !== undefined) {
            effective.date_end = patch.date_end
        }
        if (patch.date_period !== undefined) {
            effective.date_period = patch.date_period
        }
    }

    return effective
}

export function useTableAi(options: UseTableAiOptions): UseTableAiReturn {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const conversationHistory = shallowRef<readonly AiConversationTurnEntry[]>([])
    const lastAppliedLocale = shallowRef<string | null>(null)
    const lastAppliedDir = shallowRef<'ltr' | 'rtl' | null>(null)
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

    const outlierStatus = shallowRef<AiAsyncStatus>('idle')
    const outlierInvestigation = shallowRef<AiOutlierInvestigationResponse | null>(null)
    const outlierError = shallowRef<string | null>(null)
    const outlierErrorDetail = shallowRef<string | null>(null)
    const activeOutlierCardId = shallowRef<string | null>(null)

    const whatIfStatus = shallowRef<AiAsyncStatus>('idle')
    const whatIfPrompt = shallowRef('')
    const whatIfResult = shallowRef<AiWhatIfSimulationResponse | null>(null)
    const whatIfError = shallowRef<string | null>(null)
    const whatIfErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let lastSubmittedPrompt = ''
    let turnSeq = 0
    let hasNonTurnAppliedSnapshot = false
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let outlierController: AbortController | null = null
    let whatIfController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let outlierSeq = 0
    let whatIfSeq = 0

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

    const canMultiTurn = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.multi_turn === true &&
                s.capabilities.ai_multi_turn === true &&
                (s.ai.max_turns ?? 0) > 0,
        )
    })

    const maxTurns = computed<number>(() => {
        if (!canMultiTurn.value) {
            return 0
        }
        const rawConfigured = options.schema.value.ai?.max_turns
        const configured =
            typeof rawConfigured === 'number' && Number.isFinite(rawConfigured)
                ? rawConfigured
                : 5
        return Math.max(1, Math.min(10, Math.floor(configured)))
    })

    const turnCount = computed<number>(() => conversationHistory.value.length)

    function restoreSnapshot(snapshot: TableQueryState): void {
        const currentState = options.queryState.value
        const restored = cloneQueryState(snapshot)
        if (currentState.date_start !== undefined && snapshot.date_start === undefined) {
            restored.date_start = undefined
        }
        if (currentState.date_end !== undefined && snapshot.date_end === undefined) {
            restored.date_end = undefined
        }
        if (currentState.date_period !== undefined && snapshot.date_period === undefined) {
            restored.date_period = undefined
        }
        options.applyQueryState(restored)
    }

    const canMultiLanguage = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(s.ai?.multi_language && s.capabilities.ai_multi_language)
    })

    const canInvestigateOutliers = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.outlier_investigation &&
                s.capabilities.ai_outlier_investigation &&
                options.endpoints.value.ai_investigate,
        )
    })

    const canWhatIfSimulation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.what_if_simulation &&
                s.capabilities.ai_what_if_simulation &&
                options.endpoints.value.ai_what_if,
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
            if (err.status === 504 || err.code === 'query_timeout') {
                return translate(s, t, 'errors.query_timeout')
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

    function abortOutlierRequest(): void {
        outlierSeq++
        if (outlierController !== null) {
            outlierController.abort()
            outlierController = null
        }
    }

    function abortWhatIfRequest(): void {
        whatIfSeq++
        if (whatIfController !== null) {
            whatIfController.abort()
            whatIfController = null
        }
    }

    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            responseLocale?: string | null | undefined
        },
    ): Promise<AiQueryProposalResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canQuery.value || !endpoint) {
            return null
        }

        abortQueryRequest()
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode
        lastSubmittedPrompt = trimmed

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        excludedChipKeys.value = new Set()

        const wireHistory: AiConversationTurnWire[] | undefined =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? conversationHistory.value.slice(-maxTurns.value).map((turn) => ({
                      prompt: turn.prompt,
                      applied_explanation: turn.applied_explanation,
                      applied_patch: turn.applied_patch,
                  }))
                : undefined

        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(wireHistory ? { history: wireHistory } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
        }

        try {
            const response = await options.httpClient.request<AiQueryProposalResponse>({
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

        const appliedPatch = buildAppliedPatch(
            currentProposal.patch,
            snapshot,
            excludedChipKeys.value,
            mergeMode,
            options.schema.value.default_sort,
            defaultTab,
        )

        if (canMultiTurn.value) {
            const effectivePatch = buildEffectiveAiPatch(
                currentProposal.patch,
                excludedChipKeys.value,
            )
            const entry: AiConversationTurnEntry = {
                id: `turn-${++turnSeq}`,
                prompt: lastSubmittedPrompt || prompt.value.trim(),
                applied_explanation: currentProposal.explanation,
                applied_patch: effectivePatch,
                previous_state: snapshot,
                applied_at: Date.now(),
                ...(currentProposal.response_locale !== undefined
                    ? { response_locale: currentProposal.response_locale }
                    : {}),
                ...(currentProposal.response_dir !== undefined
                    ? { response_dir: currentProposal.response_dir }
                    : {}),
            }
            conversationHistory.value = [...conversationHistory.value, entry].slice(
                -maxTurns.value,
            )
            prompt.value = ''
            lastSubmittedPrompt = ''
        }

        hasNonTurnAppliedSnapshot = false
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = currentProposal.explanation
        lastAppliedLocale.value = currentProposal.response_locale ?? null
        lastAppliedDir.value = currentProposal.response_dir ?? null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = previousStateSnapshot.value !== null ? 'applied' : 'idle'
    }

    function stepBackToTurn(turnIndex: number): void {
        if (
            !Number.isInteger(turnIndex) ||
            turnIndex < 0 ||
            turnIndex >= conversationHistory.value.length
        ) {
            return
        }
        const targetTurn = conversationHistory.value[turnIndex]
        if (!targetTurn) {
            return
        }

        abortQueryRequest()
        const nextHistory = conversationHistory.value.slice(0, turnIndex)
        const newTail = nextHistory[nextHistory.length - 1] ?? null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = nextHistory
        previousStateSnapshot.value = newTail ? newTail.previous_state : null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = newTail ? newTail.applied_explanation : null
        lastAppliedLocale.value = newTail ? (newTail.response_locale ?? null) : null
        lastAppliedDir.value = newTail ? (newTail.response_dir ?? null) : null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        lastProposalMergeMode = null
        queryStatus.value = newTail ? 'applied' : 'idle'

        restoreSnapshot(targetTurn.previous_state)
    }

    function undoLastAiQuery(): void {
        if (!hasNonTurnAppliedSnapshot && canMultiTurn.value && conversationHistory.value.length > 0) {
            stepBackToTurn(conversationHistory.value.length - 1)
            return
        }

        const snapshot = previousStateSnapshot.value
        if (!snapshot) {
            return
        }

        hasNonTurnAppliedSnapshot = false
        const priorTurn =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? (conversationHistory.value[conversationHistory.value.length - 1] ?? null)
                : null

        previousStateSnapshot.value = priorTurn ? priorTurn.previous_state : null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = priorTurn ? priorTurn.applied_explanation : null
        lastAppliedLocale.value = priorTurn ? (priorTurn.response_locale ?? null) : null
        lastAppliedDir.value = priorTurn ? (priorTurn.response_dir ?? null) : null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = priorTurn ? 'applied' : 'idle'

        restoreSnapshot(snapshot)
    }

    function resetConversation(resetOptions?: {
        restoreInitialState?: boolean | undefined
    }): void {
        abortQueryRequest()
        const initialSnapshot =
            resetOptions?.restoreInitialState === true
                ? (conversationHistory.value[0]?.previous_state ?? previousStateSnapshot.value)
                : null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = []
        previousStateSnapshot.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        prompt.value = ''
        lastSubmittedPrompt = ''
        lastProposalMergeMode = null
        queryStatus.value = 'idle'

        if (initialSnapshot !== null) {
            restoreSnapshot(initialSnapshot)
        }
    }

    async function requestAiSummary(
        focusPrompt?: string,
        requestOptions?: { responseLocale?: string | null | undefined },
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
        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const body: AiSummaryRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmedFocus ? { prompt: trimmedFocus } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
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

    async function requestOutlierInvestigation(
        rawPrompt?: string | null,
    ): Promise<AiOutlierInvestigationResponse | null> {
        const endpoint = options.endpoints.value.ai_investigate
        if (!canInvestigateOutliers.value || !endpoint) {
            return null
        }

        abortOutlierRequest()
        const seq = outlierSeq
        const controller = new AbortController()
        outlierController = controller

        outlierStatus.value = 'loading'
        outlierError.value = null
        outlierErrorDetail.value = null

        const trimmed = typeof rawPrompt === 'string' ? rawPrompt.trim() : ''
        const body: AiOutlierInvestigationRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            prompt: trimmed === '' ? null : trimmed,
        }

        try {
            const response = await options.httpClient.request<AiOutlierInvestigationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            outlierInvestigation.value = response.data
            outlierError.value = null
            outlierErrorDetail.value = null
            activeOutlierCardId.value = null
            outlierStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            outlierError.value = primaryMessage
            outlierErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            outlierStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyOutlierCard(card: AiOutlierInvestigationCard): void {
        const snapshot = cloneQueryState(options.queryState.value)
        const defaultTab = options.schema.value.tabs[0]?.key ?? null
        const nextPatch = buildAppliedPatch(
            card.patch,
            snapshot,
            new Set(),
            'merge',
            options.schema.value.default_sort,
            defaultTab,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = card.id
        lastAppliedExplanation.value = card.title
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(nextPatch)
    }

    function clearOutlierInvestigation(): void {
        abortOutlierRequest()
        outlierInvestigation.value = null
        outlierError.value = null
        outlierErrorDetail.value = null
        outlierStatus.value = 'idle'
        activeOutlierCardId.value = null
    }

    function setWhatIfPrompt(value: string): void {
        whatIfPrompt.value = value
    }

    async function executeWhatIfRequest(
        body: AiWhatIfRequestPayload,
    ): Promise<AiWhatIfSimulationResponse | null> {
        const endpoint = options.endpoints.value.ai_what_if
        if (!canWhatIfSimulation.value || !endpoint) {
            return null
        }

        abortWhatIfRequest()
        const seq = whatIfSeq
        const controller = new AbortController()
        whatIfController = controller

        whatIfStatus.value = 'loading'
        whatIfError.value = null
        whatIfErrorDetail.value = null

        try {
            const response = await options.httpClient.request<AiWhatIfSimulationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            whatIfResult.value = response.data
            whatIfError.value = null
            whatIfErrorDetail.value = null
            whatIfStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            whatIfError.value = primaryMessage
            whatIfErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            whatIfStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function submitWhatIfSimulation(
        rawPrompt?: string,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (rawPrompt !== undefined) {
            whatIfPrompt.value = rawPrompt
        }
        const trimmed = whatIfPrompt.value.trim()
        if (trimmed === '' || !canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
        })
    }

    async function recalculateWhatIfSimulation(
        override: AiWhatIfSpecOverride,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (!canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            state: toNonPaginatedQueryState(options.queryState.value),
            spec_override: override,
        })
    }

    function applyWhatIfScopeToView(): boolean {
        const result = whatIfResult.value
        if (!result || !result.handoffs.filter_view.available) {
            return false
        }

        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode: 'merge' | 'replace' =
            result.spec.scope_application === 'full_table' ? 'replace' : 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        const appliedPatch = buildAppliedPatch(
            result.spec.scope_patch,
            snapshot,
            new Set<string>(),
            mergeMode,
            options.schema.value.default_sort,
            defaultTab,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = null
        lastAppliedExplanation.value =
            result.explanation.trim() !== ''
                ? result.explanation
                : result.scenario_label.trim() !== ''
                  ? result.scenario_label
                  : null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
        return true
    }

    function clearWhatIfSimulation(): void {
        abortWhatIfRequest()
        whatIfResult.value = null
        whatIfError.value = null
        whatIfErrorDetail.value = null
        whatIfStatus.value = 'idle'
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortOutlierRequest()
        abortWhatIfRequest()

        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null
                      ? 'applied'
                      : 'idle'
        }
        if (summaryStatus.value === 'loading') {
            summaryStatus.value = summary.value !== null ? 'ready' : 'idle'
        }
        if (importAssistStatus.value === 'loading') {
            importAssistStatus.value = importAssist.value !== null ? 'ready' : 'idle'
        }
        if (outlierStatus.value === 'loading') {
            outlierStatus.value = outlierInvestigation.value !== null ? 'ready' : 'idle'
        }
        if (whatIfStatus.value === 'loading') {
            whatIfStatus.value = whatIfResult.value !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canSummarize,
        canImportAssist,
        canMultiTurn,
        maxTurns,
        canMultiLanguage,
        canInvestigateOutliers,
        canWhatIfSimulation,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        conversationHistory:
            conversationHistory as Readonly<Ref<readonly AiConversationTurnEntry[]>>,
        turnCount,
        lastAppliedLocale: lastAppliedLocale as Readonly<Ref<string | null>>,
        lastAppliedDir: lastAppliedDir as Readonly<Ref<'ltr' | 'rtl' | null>>,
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
        outlierStatus: outlierStatus as Readonly<Ref<AiAsyncStatus>>,
        outlierInvestigation: outlierInvestigation as Readonly<Ref<AiOutlierInvestigationResponse | null>>,
        outlierError: outlierError as Readonly<Ref<string | null>>,
        outlierErrorDetail: outlierErrorDetail as Readonly<Ref<string | null>>,
        activeOutlierCardId: activeOutlierCardId as Readonly<Ref<string | null>>,
        whatIfStatus: whatIfStatus as Readonly<Ref<AiAsyncStatus>>,
        whatIfPrompt: whatIfPrompt as Readonly<Ref<string>>,
        whatIfResult: whatIfResult as Readonly<Ref<AiWhatIfSimulationResponse | null>>,
        whatIfError: whatIfError as Readonly<Ref<string | null>>,
        whatIfErrorDetail: whatIfErrorDetail as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        applyAiProposal,
        discardAiProposal,
        undoLastAiQuery,
        stepBackToTurn,
        resetConversation,
        requestAiSummary,
        clearAiSummary,
        requestAiImportAssist,
        applyAiImportSuggestions,
        requestOutlierInvestigation,
        applyOutlierCard,
        clearOutlierInvestigation,
        setWhatIfPrompt,
        submitWhatIfSimulation,
        recalculateWhatIfSimulation,
        applyWhatIfScopeToView,
        clearWhatIfSimulation,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

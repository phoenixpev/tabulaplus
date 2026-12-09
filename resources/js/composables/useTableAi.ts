import { computed, onScopeDispose, shallowRef, watch, type Ref } from 'vue'
import { translate } from '../formatters'
import { TableHttpError, generateIdempotencyKey } from '../transports/types'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import type {
    AiAsyncStatus,
    AiFormattingStatus,
    AiQueryStatus,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiFormattingProposalResponse,
    AiFormattingRequestPayload,
    AiFormulaExistingDraft,
    AiFormulaProposalResponse,
    AiFormulaRequestPayload,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    ConditionalFormattingRule,
    FormulaSaveSetPayload,
    SaveFormulaProposalInput,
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

function cloneFormattingRules(
    rules: readonly ConditionalFormattingRule[],
): ConditionalFormattingRule[] {
    return JSON.parse(JSON.stringify(rules)) as ConditionalFormattingRule[]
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

export function useTableAi(options: UseTableAiOptions): UseTableAiReturn {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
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

    const formattingStatus = shallowRef<AiFormattingStatus>('idle')
    const formattingPrompt = shallowRef('')
    const formattingProposal = shallowRef<AiFormattingProposalResponse | null>(null)
    const excludedFormattingRuleIds = shallowRef<ReadonlySet<string>>(new Set())
    const previousFormattingRulesSnapshot = shallowRef<readonly ConditionalFormattingRule[] | null>(
        null,
    )
    const lastFormattingExplanation = shallowRef<string | null>(null)
    const formattingError = shallowRef<string | null>(null)
    const formattingErrorDetail = shallowRef<string | null>(null)

    const formulaStatus = shallowRef<AiAsyncStatus>('idle')
    const formulaProposal = shallowRef<AiFormulaProposalResponse | null>(null)
    const formulaError = shallowRef<string | null>(null)
    const formulaErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let lastFormattingMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let formattingController: AbortController | null = null
    let formulaController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let formattingSeq = 0
    let formattingEpoch = 0
    let formulaSeq = 0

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

    const canFormatRules = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.capabilities.conditional_formatting &&
                s.capabilities.ai_conditional_formatting &&
                s.ai?.conditional_formatting &&
                options.endpoints.value.ai_conditional_formatting &&
                (options.canEditFormattingRules?.value ?? false),
        )
    })

    const formattingPreviewRules = computed<readonly ConditionalFormattingRule[]>(() => {
        const currentProposal = formattingProposal.value
        if (!currentProposal) {
            return []
        }
        const excluded = excludedFormattingRuleIds.value
        const included = currentProposal.proposed_rules.filter((rule) => !excluded.has(rule.id))
        const mergeMode =
            currentProposal.merge_mode ??
            lastFormattingMergeMode ??
            options.schema.value.ai?.formatting_merge_mode ??
            'merge'
        const base =
            mergeMode === 'merge'
                ? cloneFormattingRules(options.getFormattingRules?.() ?? [])
                : []
        const combined = [...base, ...cloneFormattingRules(included)]
        return combined.map((rule, index) => ({
            ...rule,
            priority: index,
        }))
    })

    const canAuthorFormula = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.formula_columns !== false &&
                s.capabilities.ai_formula_columns &&
                options.endpoints.value.ai_formula,
        )
    })

    function formatAiError(err: unknown, emptyCodeKey = 'ai.proposal_empty'): string {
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
                const translated = translate(s, t, emptyCodeKey)
                if (translated === 'ai.formatting.proposal_empty') {
                    return 'Could not translate your prompt into valid conditional formatting rules.'
                }
                return translated
            }
            if (err.code === 'no_referenceable_columns') {
                return translate(s, t, 'ai.no_referenceable_columns')
            }
            if (err.code === 'ai_formula_invalid') {
                return translate(s, t, 'ai.formula_invalid')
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

    function abortFormattingRequest(): void {
        formattingSeq++
        if (formattingController !== null) {
            formattingController.abort()
            formattingController = null
        }
    }

    function abortFormulaRequest(): void {
        formulaSeq++
        if (formulaController !== null) {
            formulaController.abort()
            formulaController = null
        }
    }

    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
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

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        excludedChipKeys.value = new Set()

        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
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

        previousStateSnapshot.value = snapshot
        lastAppliedExplanation.value = currentProposal.explanation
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

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        if (!snapshot) {
            return
        }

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

        previousStateSnapshot.value = null
        lastAppliedExplanation.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'idle'

        options.applyQueryState(restored)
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

    function setFormattingPrompt(value: string): void {
        formattingPrompt.value = value
    }

    function clearFormattingDraftState(keepUndoSnapshot = false): void {
        formattingProposal.value = null
        excludedFormattingRuleIds.value = new Set()
        formattingError.value = null
        formattingErrorDetail.value = null
        if (!keepUndoSnapshot) {
            previousFormattingRulesSnapshot.value = null
            lastFormattingExplanation.value = null
        }
        options.setDraftFormattingRules?.(null)
    }

    function resetFormattingState(): void {
        formattingEpoch++
        abortFormattingRequest()
        lastFormattingMergeMode = null
        clearFormattingDraftState(false)
        formattingStatus.value = 'idle'
    }

    async function submitAiFormatting(
        rawPrompt: string,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiFormattingProposalResponse | null> {
        formattingPrompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_conditional_formatting
        if (trimmed === '' || !canFormatRules.value || !endpoint) {
            return null
        }

        abortFormattingRequest()
        const seq = formattingSeq
        const controller = new AbortController()
        formattingController = controller

        const mergeMode =
            requestOptions?.mergeMode ??
            options.schema.value.ai?.formatting_merge_mode ??
            'merge'
        lastFormattingMergeMode = mergeMode

        formattingStatus.value = 'loading'
        formattingError.value = null
        formattingErrorDetail.value = null
        excludedFormattingRuleIds.value = new Set()

        const existingRules = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const body: AiFormattingRequestPayload = {
            prompt: trimmed,
            merge_mode: mergeMode,
            existing_rules: existingRules,
        }

        try {
            const response = await options.httpClient.request<AiFormattingProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== formattingSeq || controller.signal.aborted) {
                return null
            }

            formattingController = null
            if (!canFormatRules.value) {
                clearFormattingDraftState()
                formattingStatus.value = 'idle'
                return null
            }

            formattingProposal.value = response.data
            excludedFormattingRuleIds.value = new Set()
            formattingError.value = null
            formattingErrorDetail.value = null
            formattingStatus.value = 'preview'
            options.setDraftFormattingRules?.(formattingPreviewRules.value)
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== formattingSeq || controller.signal.aborted) {
                return null
            }

            formattingController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingProposal.value = null
            excludedFormattingRuleIds.value = new Set()
            options.setDraftFormattingRules?.(null)
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function toggleProposedFormattingRule(ruleId: string): void {
        const next = new Set(excludedFormattingRuleIds.value)
        if (next.has(ruleId)) {
            next.delete(ruleId)
        } else {
            next.add(ruleId)
        }
        excludedFormattingRuleIds.value = next
        if (formattingProposal.value !== null) {
            options.setDraftFormattingRules?.(formattingPreviewRules.value)
        }
    }

    async function saveAiFormattingProposal(): Promise<boolean> {
        const currentProposal = formattingProposal.value
        if (!currentProposal || !options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        const committedSnapshot = cloneFormattingRules(options.getFormattingRules?.() ?? [])
        const rulesToSave = cloneFormattingRules(formattingPreviewRules.value)
        const priorUndoSnapshot = previousFormattingRulesSnapshot.value
        const epoch = formattingEpoch

        formattingStatus.value = 'saving'
        formattingError.value = null
        formattingErrorDetail.value = null

        try {
            await options.saveFormattingRules(rulesToSave)
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = committedSnapshot
            lastFormattingExplanation.value = currentProposal.explanation
            formattingProposal.value = null
            excludedFormattingRuleIds.value = new Set()
            options.setDraftFormattingRules?.(null)
            formattingError.value = null
            formattingErrorDetail.value = null
            formattingStatus.value = 'saved'
            return true
        } catch (err) {
            if (epoch !== formattingEpoch) {
                return false
            }
            previousFormattingRulesSnapshot.value = priorUndoSnapshot
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'preview'
            options.onError?.(errObj)
            return false
        }
    }

    function discardAiFormattingProposal(): void {
        abortFormattingRequest()
        clearFormattingDraftState(true)
        formattingStatus.value =
            previousFormattingRulesSnapshot.value !== null ? 'saved' : 'idle'
    }

    async function undoLastAiFormatting(): Promise<boolean> {
        const snapshot = previousFormattingRulesSnapshot.value
        if (!snapshot || !options.saveFormattingRules || !canFormatRules.value) {
            return false
        }

        const restored = cloneFormattingRules(snapshot)
        const epoch = formattingEpoch
        formattingStatus.value = 'saving'
        formattingError.value = null
        formattingErrorDetail.value = null

        try {
            await options.saveFormattingRules(restored)
            if (epoch !== formattingEpoch) {
                return false
            }
            clearFormattingDraftState(false)
            formattingStatus.value = 'idle'
            return true
        } catch (err) {
            if (epoch !== formattingEpoch) {
                return false
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err, 'ai.formatting.proposal_empty')
            formattingError.value = primaryMessage
            formattingErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formattingStatus.value = 'saved'
            options.onError?.(errObj)
            return false
        }
    }

    watch(canFormatRules, (allowed) => {
        if (!allowed) {
            resetFormattingState()
        }
    })

    if (options.activeViewId) {
        watch(
            options.activeViewId,
            (nextViewId, prevViewId) => {
                if (nextViewId !== prevViewId) {
                    resetFormattingState()
                }
            },
            { flush: 'sync' },
        )
    }

    async function authorFormula(
        rawPrompt: string,
        requestOptions?: { existingFormula?: AiFormulaExistingDraft | null | undefined },
    ): Promise<AiFormulaProposalResponse | null> {
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_formula
        if (trimmed === '' || !canAuthorFormula.value || !endpoint) {
            return null
        }

        abortFormulaRequest()
        const seq = formulaSeq
        const controller = new AbortController()
        formulaController = controller

        formulaStatus.value = 'loading'
        formulaError.value = null
        formulaErrorDetail.value = null

        const currentState = options.queryState.value
        const body: AiFormulaRequestPayload = {
            prompt: trimmed,
            state: {
                ...toNonPaginatedQueryState(currentState),
                page: currentState.page,
                per_page: currentState.per_page,
            },
            ...(requestOptions?.existingFormula !== undefined
                ? { existing_formula: requestOptions.existingFormula }
                : {}),
        }

        try {
            const response = await options.httpClient.request<AiFormulaProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== formulaSeq || controller.signal.aborted) {
                return null
            }

            formulaController = null
            formulaProposal.value = response.data
            formulaError.value = null
            formulaErrorDetail.value = null
            formulaStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== formulaSeq || controller.signal.aborted) {
                return null
            }

            formulaController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            formulaError.value = primaryMessage
            formulaErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            formulaStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearFormulaProposal(): void {
        abortFormulaRequest()
        formulaProposal.value = null
        formulaError.value = null
        formulaErrorDetail.value = null
        formulaStatus.value = 'idle'
    }

    async function saveFormulaProposal(input: SaveFormulaProposalInput): Promise<boolean> {
        const normalized: FormulaSaveSetPayload =
            'operation' in input && input.operation !== undefined
                ? input
                : {
                      ...input,
                      operation: 'save_formula_column',
                  }

        formulaError.value = null
        formulaErrorDetail.value = null

        try {
            if (options.saveFormulaColumn) {
                const saved = await options.saveFormulaColumn(normalized)
                return saved !== false
            }

            const setEndpoint = options.endpoints.value.set
            if (!setEndpoint) {
                return false
            }

            await options.httpClient.request({
                url: setEndpoint,
                method: 'POST',
                body: normalized,
                idempotencyKey: generateIdempotencyKey(),
            })
            return true
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            formulaError.value = primaryMessage
            formulaErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            options.onError?.(errObj)
            return false
        }
    }
    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortFormattingRequest()
        abortFormulaRequest()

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
        if (formattingStatus.value === 'loading') {
            formattingStatus.value =
                formattingProposal.value !== null
                    ? 'preview'
                    : previousFormattingRulesSnapshot.value !== null
                      ? 'saved'
                      : 'idle'
        }
        if (formulaStatus.value === 'loading') {
            formulaStatus.value = formulaProposal.value !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canSummarize,
        canImportAssist,
        canFormatRules,
        canAuthorFormula,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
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
        formattingStatus: formattingStatus as Readonly<Ref<AiFormattingStatus>>,
        formattingPrompt: formattingPrompt as Readonly<Ref<string>>,
        formattingProposal: formattingProposal as Readonly<Ref<AiFormattingProposalResponse | null>>,
        excludedFormattingRuleIds:
            excludedFormattingRuleIds as Readonly<Ref<ReadonlySet<string>>>,
        formattingPreviewRules,
        previousFormattingRulesSnapshot:
            previousFormattingRulesSnapshot as Readonly<
                Ref<readonly ConditionalFormattingRule[] | null>
            >,
        lastFormattingExplanation: lastFormattingExplanation as Readonly<Ref<string | null>>,
        formattingError: formattingError as Readonly<Ref<string | null>>,
        formattingErrorDetail: formattingErrorDetail as Readonly<Ref<string | null>>,
        formulaStatus: formulaStatus as Readonly<Ref<AiAsyncStatus>>,
        formulaProposal: formulaProposal as Readonly<Ref<AiFormulaProposalResponse | null>>,
        formulaError: formulaError as Readonly<Ref<string | null>>,
        formulaErrorDetail: formulaErrorDetail as Readonly<Ref<string | null>>,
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
        setFormattingPrompt,
        submitAiFormatting,
        toggleProposedFormattingRule,
        saveAiFormattingProposal,
        discardAiFormattingProposal,
        undoLastAiFormatting,
        resetFormattingState,
        authorFormula,
        clearFormulaProposal,
        saveFormulaProposal,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

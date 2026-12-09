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
    AiChartSnapshot,
    AiQueryStatus,
    ComposedAiChartEntry,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiChartProposalSpec,
    AiChartResolveRequestPayload,
    AiChartResolveResponse,
    AiChartType,
    AiDiagnosticActionScope,
    AiDiagnosticLookupClause,
    AiDiagnosticRemediation,
    AiDiagnosticRequestPayload,
    AiDiagnosticResponse,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
} from '../types/wire'

const MAX_COMPOSED_CHARTS = 4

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

function mergeFiltersPatch(
    patchFilters: Record<string, FilterValue>,
    baseFilters: Record<string, FilterValue>,
    excluded?: ReadonlySet<string>,
    fallbackFilters?: Record<string, FilterValue>,
): Record<string, FilterValue> {
    const nextFilters: Record<string, FilterValue> = { ...baseFilters }

    for (const [key, value] of Object.entries(patchFilters)) {
        if (excluded?.has(`filter:${key}`)) {
            if (fallbackFilters && key in fallbackFilters) {
                const prior = fallbackFilters[key]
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

    return cleanFilterMap(nextFilters)
}

function buildDiagnosticQueryPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
): Partial<TableQueryState> {
    const nextPatch: Partial<TableQueryState> = {
        page: 1,
        cursor: null,
    }

    if (patch.search !== undefined) {
        nextPatch.search = patch.search ?? ''
    }
    if (patch.filters !== undefined) {
        nextPatch.filters = mergeFiltersPatch(patch.filters, snapshot.filters)
    }
    if (patch.sort !== undefined) {
        nextPatch.sort = patch.sort.map((clause) => ({ ...clause }))
    }
    if (patch.tab !== undefined) {
        nextPatch.tab = patch.tab
    }
    if (patch.filter_presets !== undefined) {
        nextPatch.filter_presets = [...patch.filter_presets]
    }
    if (patch.group_by !== undefined) {
        nextPatch.group_by = patch.group_by
    }
    if (patch.mode !== undefined) {
        nextPatch.mode = patch.mode
    }
    if (patch.per_page !== undefined) {
        nextPatch.per_page = patch.per_page
    }
    if (patch.date_start !== undefined) {
        nextPatch.date_start = patch.date_start
    }
    if (patch.date_end !== undefined) {
        nextPatch.date_end = patch.date_end
    }
    if (patch.date_period !== undefined) {
        nextPatch.date_period = patch.date_period
    }

    return nextPatch
}

function hasNonEmptyQueryPatch(patch: AiQueryPatch): boolean {
    return (
        patch.search !== undefined ||
        (patch.filters !== undefined && Object.keys(patch.filters).length > 0) ||
        patch.sort !== undefined ||
        patch.tab !== undefined ||
        patch.filter_presets !== undefined ||
        patch.group_by !== undefined ||
        patch.mode !== undefined ||
        patch.per_page !== undefined ||
        patch.date_start !== undefined ||
        patch.date_end !== undefined ||
        patch.date_period !== undefined
    )
}

function toWireChartSpec(
    spec: AiChartProposalSpec,
    patch?: Partial<AiChartResolveRequestPayload['spec']>,
): AiChartResolveRequestPayload['spec'] {
    const baseChartType: AiChartType | 'pie' = spec.pie_style ? 'pie' : spec.chart_type
    const nextChartType = patch?.chart_type ?? baseChartType
    const nextDateBucket =
        patch && 'date_bucket' in patch ? (patch.date_bucket ?? null) : spec.date_bucket
    const nextSortDirection =
        nextDateBucket !== null ? 'asc' : (patch?.sort_direction ?? spec.sort_direction)

    return {
        chart_type: nextChartType,
        title: patch?.title ?? spec.title,
        x_column: patch?.x_column ?? spec.x_column,
        date_bucket: nextDateBucket,
        aggregate: patch?.aggregate ?? spec.aggregate,
        metric_column:
            patch && 'metric_column' in patch ? (patch.metric_column ?? null) : spec.metric_column,
        series_column:
            patch && 'series_column' in patch ? (patch.series_column ?? null) : spec.series_column,
        limit: patch?.limit ?? spec.limit,
        include_other: patch?.include_other ?? spec.include_other,
        sort_direction: nextSortDirection,
    }
}

function buildCandidateState(
    currentProposal: AiQueryProposalResponse,
    currentState: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    defaultSort: TableQueryState['sort'],
    defaultTab: string | null,
    stagedFilters: Record<string, FilterValue>,
): Partial<TableQueryState> {
    const base = cloneQueryState(currentState)
    const patch = buildAppliedPatch(
        currentProposal.patch,
        base,
        excluded,
        mergeMode,
        defaultSort,
        defaultTab,
    )
    const mergedState: TableQueryState = {
        ...base,
        ...patch,
        filters: cleanFilterMap({
            ...(patch.filters ?? base.filters),
            ...stagedFilters,
        }),
    }
    return toNonPaginatedQueryState(mergedState)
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
        nextPatch.filters = mergeFiltersPatch(
            patch.filters,
            mergeMode === 'replace' ? {} : snapshot.filters,
            excluded,
            mergeMode === 'replace' ? snapshot.filters : undefined,
        )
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
    const previousChartSnapshot = shallowRef<AiChartSnapshot | null>(null)
    const stagedChartFilters = shallowRef<Record<string, FilterValue>>({})
    const chartPreviewStatus = shallowRef<'idle' | 'loading' | 'error'>('idle')
    const chartPreviewOverride = shallowRef<AiChartResolveResponse | null>(null)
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

    const diagnosticStatus = shallowRef<AiAsyncStatus>('idle')
    const diagnosticResult = shallowRef<AiDiagnosticResponse | null>(null)
    const diagnosticError = shallowRef<string | null>(null)
    const diagnosticErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let previewController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let diagnosticController: AbortController | null = null
    const resolveControllers = new Map<string, { controller: AbortController; seq: number }>()
    let querySeq = 0
    let previewSeq = 0
    let summarySeq = 0
    let importSeq = 0
    let diagnosticSeq = 0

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

    const canChartComposer = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.chart_composer &&
                s.capabilities.ai_chart_composer &&
                options.endpoints.value.ai_chart_resolve,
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

    const canDiagnose = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.diagnostics &&
                s.capabilities.ai_diagnostics &&
                options.endpoints.value.ai_diagnose,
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
                return translate(s, t, 'ai.diagnostics_timeout')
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

    function abortPreviewRequest(): void {
        previewSeq++
        if (previewController !== null) {
            previewController.abort()
            previewController = null
        }
    }

    function abortAllChartResolves(): void {
        for (const entry of resolveControllers.values()) {
            entry.seq++
            entry.controller.abort()
        }
        resolveControllers.clear()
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

    function abortDiagnosticRequest(): void {
        diagnosticSeq++
        if (diagnosticController !== null) {
            diagnosticController.abort()
            diagnosticController = null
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
        abortPreviewRequest()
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
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}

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
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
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
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
            queryError.value = primaryMessage
            queryErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            queryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function resolveChartForState(
        spec: AiChartProposalSpec,
        state: Partial<TableQueryState>,
    ): Promise<AiChartResolveResponse | null> {
        const endpoint = options.endpoints.value.ai_chart_resolve
        if (!canChartComposer.value || !endpoint) {
            return null
        }

        const existing = resolveControllers.get(spec.key)
        const nextSeq = (existing?.seq ?? 0) + 1
        existing?.controller.abort()

        const controller = new AbortController()
        resolveControllers.set(spec.key, { controller, seq: nextSeq })

        const body: AiChartResolveRequestPayload = {
            spec: toWireChartSpec(spec),
            state,
        }

        try {
            const response = await options.httpClient.request<AiChartResolveResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            const latest = resolveControllers.get(spec.key)
            if (!latest || latest.seq !== nextSeq || controller.signal.aborted) {
                return null
            }

            resolveControllers.delete(spec.key)
            return response.data
        } catch (err) {
            const latest = resolveControllers.get(spec.key)
            if (isAbortError(err) || !latest || latest.seq !== nextSeq || controller.signal.aborted) {
                return null
            }

            resolveControllers.delete(spec.key)
            const errObj = err instanceof Error ? err : new Error(String(err))
            options.onError?.(errObj)
            return null
        }
    }

    async function updateProposedChartSpec(
        patch: Partial<AiChartResolveRequestPayload['spec']>,
        filterOverride?: Record<string, FilterValue>,
    ): Promise<AiChartResolveResponse | null> {
        const currentProposal = proposal.value
        const currentSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal?.chart_proposal ?? null
        const endpoint = options.endpoints.value.ai_chart_resolve
        if (!currentProposal || !currentSpec || !canChartComposer.value || !endpoint) {
            return null
        }

        if (filterOverride !== undefined) {
            const nextStaged: Record<string, FilterValue> = { ...stagedChartFilters.value }
            for (const [key, value] of Object.entries(filterOverride)) {
                if (value === null || isEmptyFilterValue(value)) {
                    delete nextStaged[key]
                } else {
                    nextStaged[key] = value
                }
            }
            stagedChartFilters.value = nextStaged
        }

        abortPreviewRequest()
        const seq = previewSeq
        const controller = new AbortController()
        previewController = controller
        chartPreviewStatus.value = 'loading'

        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null
        const candidateState = buildCandidateState(
            currentProposal,
            options.queryState.value,
            excludedChipKeys.value,
            mergeMode,
            options.schema.value.default_sort,
            defaultTab,
            stagedChartFilters.value,
        )

        const body: AiChartResolveRequestPayload = {
            spec: toWireChartSpec(currentSpec, patch),
            state: candidateState,
        }

        try {
            const response = await options.httpClient.request<AiChartResolveResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== previewSeq || controller.signal.aborted) {
                return null
            }

            previewController = null
            chartPreviewOverride.value = response.data
            chartPreviewStatus.value = 'idle'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== previewSeq || controller.signal.aborted) {
                return null
            }

            previewController = null
            chartPreviewStatus.value = 'error'
            const errObj = err instanceof Error ? err : new Error(String(err))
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

        const currentProposal = proposal.value
        const effectiveSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal?.chart_proposal ?? null
        if (!currentProposal || !effectiveSpec || !canChartComposer.value || chipKey.startsWith('chart:')) {
            return
        }

        const chartChip = currentProposal.applied_chips.find((chip) => chip.type === 'chart')
        const chartChipKey = chartChip ? buildProposalChipKey(chartChip) : `chart:${effectiveSpec.key}`
        if (!next.has(chartChipKey)) {
            void updateProposedChartSpec({})
        }
    }

    function applyAiProposal(): void {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        const excluded = excludedChipKeys.value
        const stagedFilters = stagedChartFilters.value
        const hasStagedFilters = Object.keys(stagedFilters).length > 0
        const hasNonChartChip = currentProposal.applied_chips.some(
            (chip) => chip.type !== 'chart' && !excluded.has(buildProposalChipKey(chip)),
        )
        const hasUnchippedPatch =
            currentProposal.applied_chips.every((chip) => chip.type === 'chart') &&
            hasNonEmptyQueryPatch(currentProposal.patch)
        const hasEffectiveQueryPatch = hasNonChartChip || hasStagedFilters || hasUnchippedPatch

        const effectiveSpec =
            chartPreviewOverride.value?.chart_proposal ?? currentProposal.chart_proposal ?? null
        const effectivePreview =
            chartPreviewOverride.value?.chart_preview ?? currentProposal.chart_preview ?? null
        const chartChip = currentProposal.applied_chips.find((chip) => chip.type === 'chart')
        const isChartExcluded = chartChip
            ? excluded.has(buildProposalChipKey(chartChip))
            : effectiveSpec
              ? excluded.has(`chart:${effectiveSpec.key}`)
              : false
        const activeChartEntry: ComposedAiChartEntry | null =
            effectiveSpec &&
            effectivePreview &&
            !isChartExcluded &&
            effectivePreview.currency_status !== 'blocked'
                ? { spec: effectiveSpec, preview: effectivePreview }
                : null

        if (!hasEffectiveQueryPatch && activeChartEntry === null) {
            return
        }

        abortPreviewRequest()
        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        const appliedPatch = buildAppliedPatch(
            currentProposal.patch,
            snapshot,
            excluded,
            mergeMode,
            options.schema.value.default_sort,
            defaultTab,
        )
        if (hasStagedFilters) {
            appliedPatch.filters = cleanFilterMap({
                ...(appliedPatch.filters ?? snapshot.filters),
                ...stagedFilters,
            })
        }

        let nextChartSnapshot: AiChartSnapshot | null = null
        let capturedPrevCharts: AiChartSnapshot | null = null
        if (activeChartEntry !== null && options.getChartSnapshot && options.applyChartSnapshot) {
            const prior = options.getChartSnapshot()
            capturedPrevCharts = {
                composedCharts: [...prior.composedCharts],
                isChartsExpanded: prior.isChartsExpanded,
            }
            const withoutDup = prior.composedCharts.filter(
                (entry) => entry.spec.key !== activeChartEntry.spec.key,
            )
            const combined = [...withoutDup, activeChartEntry]
            const bounded =
                combined.length > MAX_COMPOSED_CHARTS
                    ? combined.slice(combined.length - MAX_COMPOSED_CHARTS)
                    : combined
            nextChartSnapshot = {
                composedCharts: bounded,
                isChartsExpanded: true,
            }
        }

        previousStateSnapshot.value = hasEffectiveQueryPatch ? snapshot : null
        previousChartSnapshot.value = capturedPrevCharts
        lastAppliedExplanation.value = currentProposal.explanation
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        if (hasEffectiveQueryPatch) {
            options.applyQueryState(appliedPatch)
        }
        if (nextChartSnapshot !== null && options.applyChartSnapshot) {
            options.applyChartSnapshot(nextChartSnapshot)
        }
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        abortPreviewRequest()
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value =
            previousStateSnapshot.value !== null || previousChartSnapshot.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        const chartSnapshot = previousChartSnapshot.value
        if (!snapshot && !chartSnapshot) {
            return
        }

        abortPreviewRequest()
        previousStateSnapshot.value = null
        previousChartSnapshot.value = null
        lastAppliedExplanation.value = null
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'idle'

        if (snapshot) {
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

        if (chartSnapshot && options.applyChartSnapshot) {
            options.applyChartSnapshot({
                composedCharts: [...chartSnapshot.composedCharts],
                isChartsExpanded: chartSnapshot.isChartsExpanded,
            })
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

    async function executeDiagnosticRequest(
        body: AiDiagnosticRequestPayload,
    ): Promise<AiDiagnosticResponse | null> {
        const endpoint = options.endpoints.value.ai_diagnose
        if (!canDiagnose.value || !endpoint) {
            return null
        }

        abortDiagnosticRequest()
        const seq = diagnosticSeq
        const controller = new AbortController()
        diagnosticController = controller

        diagnosticStatus.value = 'loading'
        diagnosticError.value = null
        diagnosticErrorDetail.value = null

        try {
            const response = await options.httpClient.request<AiDiagnosticResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== diagnosticSeq || controller.signal.aborted) {
                return null
            }

            diagnosticController = null
            diagnosticResult.value = response.data
            diagnosticError.value = null
            diagnosticErrorDetail.value = null
            diagnosticStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== diagnosticSeq || controller.signal.aborted) {
                return null
            }

            diagnosticController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            diagnosticResult.value = null
            diagnosticError.value = primaryMessage
            diagnosticErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            diagnosticStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function diagnoseMissingRecord(
        promptOrLookup: string | AiDiagnosticLookupClause[],
    ): Promise<AiDiagnosticResponse | null> {
        if (typeof promptOrLookup === 'string') {
            const trimmed = promptOrLookup.trim()
            if (trimmed === '') {
                return null
            }
            return executeDiagnosticRequest({
                mode: 'missing_record',
                prompt: trimmed,
                state: toNonPaginatedQueryState(options.queryState.value),
            })
        }

        if (promptOrLookup.length === 0) {
            return null
        }

        return executeDiagnosticRequest({
            mode: 'missing_record',
            lookup: promptOrLookup,
            state: toNonPaginatedQueryState(options.queryState.value),
        })
    }

    async function diagnoseActionEligibility(params: {
        rowKeys: string[]
        actionKey?: string | null | undefined
        actionScope?: AiDiagnosticActionScope | null | undefined
        prompt?: string | null | undefined
        selectAllMatching?: boolean | undefined
    }): Promise<AiDiagnosticResponse | null> {
        const trimmedPrompt = params.prompt?.trim() ?? ''
        if (params.rowKeys.length === 0 && trimmedPrompt === '') {
            return null
        }

        const body: AiDiagnosticRequestPayload = {
            mode: 'action_eligibility',
            row_keys: params.rowKeys,
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(params.actionKey !== undefined && params.actionKey !== null
                ? { action_key: params.actionKey }
                : {}),
            ...(params.actionScope !== undefined && params.actionScope !== null
                ? { action_scope: params.actionScope }
                : {}),
            ...(trimmedPrompt !== '' ? { prompt: trimmedPrompt } : {}),
            ...(params.selectAllMatching !== undefined
                ? { select_all_matching: params.selectAllMatching }
                : {}),
        }

        return executeDiagnosticRequest(body)
    }

    async function diagnosePrompt(
        rawPrompt: string,
        selectedRowKeys?: string[],
    ): Promise<AiDiagnosticResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const hasRowKeys = Boolean(selectedRowKeys && selectedRowKeys.length > 0)
        if (trimmed === '' && !hasRowKeys) {
            return null
        }

        const body: AiDiagnosticRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmed !== '' ? { prompt: trimmed } : {}),
            ...(hasRowKeys && selectedRowKeys ? { row_keys: selectedRowKeys } : {}),
        }

        return executeDiagnosticRequest(body)
    }

    function applyDiagnosticRemediation(remediation: AiDiagnosticRemediation): void {
        diagnosticError.value = null
        diagnosticErrorDetail.value = null

        if (remediation.kind === 'query_patch' && remediation.query_patch !== null) {
            abortPreviewRequest()
            const snapshot = cloneQueryState(options.queryState.value)
            const nextPatch = buildDiagnosticQueryPatch(remediation.query_patch, snapshot)

            previousStateSnapshot.value = snapshot
            previousChartSnapshot.value = null
            lastAppliedExplanation.value = remediation.label
            proposal.value = null
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
            excludedChipKeys.value = new Set()
            queryError.value = null
            queryErrorDetail.value = null
            queryStatus.value = 'applied'

            options.applyQueryState(nextPatch)
            return
        }

        if (remediation.kind === 'selection_patch' && remediation.selection_patch !== null) {
            options.applySelectionPatch?.(remediation.selection_patch)
        }
    }

    function clearDiagnostics(): void {
        abortDiagnosticRequest()
        diagnosticResult.value = null
        diagnosticError.value = null
        diagnosticErrorDetail.value = null
        diagnosticStatus.value = 'idle'
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortPreviewRequest()
        abortAllChartResolves()
        abortSummaryRequest()
        abortImportRequest()
        abortDiagnosticRequest()

        if (chartPreviewStatus.value === 'loading') {
            chartPreviewStatus.value = 'idle'
        }
        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null || previousChartSnapshot.value !== null
                      ? 'applied'
                      : 'idle'
        }
        if (summaryStatus.value === 'loading') {
            summaryStatus.value = summary.value !== null ? 'ready' : 'idle'
        }
        if (importAssistStatus.value === 'loading') {
            importAssistStatus.value = importAssist.value !== null ? 'ready' : 'idle'
        }
        if (diagnosticStatus.value === 'loading') {
            diagnosticStatus.value = diagnosticResult.value !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canChartComposer,
        canSummarize,
        canImportAssist,
        canDiagnose,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        previousChartSnapshot: previousChartSnapshot as Readonly<Ref<AiChartSnapshot | null>>,
        stagedChartFilters: stagedChartFilters as Readonly<Ref<Record<string, FilterValue>>>,
        chartPreviewStatus: chartPreviewStatus as Readonly<Ref<'idle' | 'loading' | 'error'>>,
        chartPreviewOverride: chartPreviewOverride as Readonly<Ref<AiChartResolveResponse | null>>,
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
        diagnosticStatus: diagnosticStatus as Readonly<Ref<AiAsyncStatus>>,
        diagnosticResult: diagnosticResult as Readonly<Ref<AiDiagnosticResponse | null>>,
        diagnosticError: diagnosticError as Readonly<Ref<string | null>>,
        diagnosticErrorDetail: diagnosticErrorDetail as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        applyAiProposal,
        discardAiProposal,
        undoLastAiQuery,
        updateProposedChartSpec,
        resolveChartForState,
        requestAiSummary,
        clearAiSummary,
        requestAiImportAssist,
        applyAiImportSuggestions,
        diagnoseMissingRecord,
        diagnoseActionEligibility,
        diagnosePrompt,
        applyDiagnosticRemediation,
        clearDiagnostics,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

import { computed, onScopeDispose, shallowRef, watch, type Ref } from 'vue'
import { formatDate, translate } from '../formatters'
import { serializeQueryStateKey, TableHttpError } from '../transports/types'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import { isSameOriginSafeUrl } from '../utils/url'
import type {
    AiAsyncStatus,
    AiBriefSnapshot,
    AiBudgetExceededInfo,
    AiQueryStatus,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { FilterValue, NonPaginatedTableQueryState, TableQueryState } from '../types/state'
import type {
    AiBriefFormat,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiPromptDeleteResponse,
    AiPromptLibraryListResponse,
    AiPromptMutationResponse,
    AiPromptSavePayload,
    AiPromptTemplateSchema,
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

function extractBudgetExceededInfo(
    err: unknown,
    schema: TableSchema,
): AiBudgetExceededInfo | null {
    if (!(err instanceof TableHttpError) || !err.isTokenBudgetExceeded) {
        return null
    }

    let formattedResetAt: string | null = null
    if (err.resetAt !== null) {
        const parsed = new Date(err.resetAt)
        if (!Number.isNaN(parsed.getTime())) {
            const formatted = formatDate(parsed, {
                locale: schema.locale,
                timezone: schema.timezone,
                format: 'datetime',
            })
            if (formatted.trim() !== '') {
                formattedResetAt = formatted
            }
        }
    }

    return {
        scope: err.budgetScope,
        resetAt: err.resetAt,
        retryAfter: err.retryAfter,
        formattedResetAt,
    }
}

function isAbortError(err: unknown): boolean {
    if (err instanceof DOMException && err.name === 'AbortError') {
        return true
    }
    return err instanceof Error && err.name === 'AbortError'
}

const SAFE_SNAPSHOT_ID_RE = /^[A-Za-z0-9_-]{8,64}$/
const UNSAFE_SNAPSHOT_URL_CHARS =
    /[\u0000-\u001F\u007F\u202A-\u202E\u2066-\u2069\s\\<>"'`|]/

function validateSnapshotResponseUrl(
    rawUrl: unknown,
    urlParamPrefix: string | null | undefined,
): string | null {
    if (typeof rawUrl !== 'string' || rawUrl === '' || UNSAFE_SNAPSHOT_URL_CHARS.test(rawUrl)) {
        return null
    }
    if (rawUrl.startsWith('//') || rawUrl.startsWith('/\\') || !isSameOriginSafeUrl(rawUrl)) {
        return null
    }
    try {
        const base =
            typeof window !== 'undefined' &&
            window.location &&
            window.location.origin &&
            window.location.origin !== 'null'
                ? window.location.href
                : 'https://placeholder.local/'
        const resolved = new URL(rawUrl, base)
        if (resolved.username !== '' || resolved.password !== '') {
            return null
        }
        const prefix = urlParamPrefix?.trim()
        const paramVal =
            (prefix ? resolved.searchParams.get(`${prefix}[snapshot]`) : null) ??
            resolved.searchParams.get('snapshot')
        if (!paramVal || !SAFE_SNAPSHOT_ID_RE.test(paramVal)) {
            return null
        }
        return rawUrl
    } catch {
        return null
    }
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

const DANGEROUS_PAYLOAD_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

function hasDangerousPayloadKeys(value: unknown): boolean {
    if (value === null || typeof value !== 'object') {
        return false
    }
    if (Array.isArray(value)) {
        return value.some(hasDangerousPayloadKeys)
    }
    for (const key of Object.getOwnPropertyNames(value)) {
        if (DANGEROUS_PAYLOAD_KEYS.has(key)) {
            return true
        }
        const entry = (value as Record<string, unknown>)[key]
        if (hasDangerousPayloadKeys(entry)) {
            return true
        }
    }
    return false
}

function sanitizeTemplateParamsObject(
    params: Record<string, string | number | null>,
): Record<string, string | number | null> {
    const clean: Record<string, string | number | null> = {}
    for (const key of Object.getOwnPropertyNames(params)) {
        if (DANGEROUS_PAYLOAD_KEYS.has(key)) {
            continue
        }
        const val = params[key]
        if (val !== undefined) {
            clean[key] = val
        }
    }
    return clean
}

function promptScopeRank(tpl: AiPromptTemplateSchema): number {
    if (tpl.source === 'code' || tpl.scope === 'code') {
        return 0
    }
    if (tpl.scope === 'team') {
        return 1
    }
    return 2
}

function sortPromptTemplatesList(
    list: readonly AiPromptTemplateSchema[],
): AiPromptTemplateSchema[] {
    return [...list].sort((a, b) => {
        if (a.is_pinned !== b.is_pinned) {
            return a.is_pinned ? -1 : 1
        }
        const rankDiff = promptScopeRank(a) - promptScopeRank(b)
        if (rankDiff !== 0) {
            return rankDiff
        }
        return a.title.localeCompare(b.title, undefined, { sensitivity: 'base' })
    })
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
    const queryBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)

    const summaryStatus = shallowRef<AiAsyncStatus>('idle')
    const summary = shallowRef<AiSummaryResponse | null>(null)
    const summaryQueryState = shallowRef<NonPaginatedTableQueryState | null>(null)
    const summaryError = shallowRef<string | null>(null)
    const summaryErrorDetail = shallowRef<string | null>(null)
    const summaryBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)

    const briefSnapshot = shallowRef<AiBriefSnapshot | null>(null)
    const briefSnapshotStatus = shallowRef<'idle' | 'creating' | 'ready' | 'error'>('idle')
    const briefSnapshotError = shallowRef<string | null>(null)

    const importAssistStatus = shallowRef<AiAsyncStatus>('idle')
    const importAssist = shallowRef<AiImportAssistResponse | null>(null)
    const importAssistError = shallowRef<string | null>(null)
    const importAssistErrorDetail = shallowRef<string | null>(null)
    const importAssistBudgetExceeded = shallowRef<AiBudgetExceededInfo | null>(null)

    const promptLibraryStatus = shallowRef<AiAsyncStatus>('idle')
    const promptTemplates = shallowRef<readonly AiPromptTemplateSchema[]>([])
    const promptLibraryError = shallowRef<string | null>(null)
    const promptOwnedCount = shallowRef(0)
    const activePromptTemplateId = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let promptLibraryController: AbortController | null = null
    let promptMutationController: AbortController | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let briefSnapshotSeq = 0
    let inflightSnapshotStateKey: string | null = null
    let inflightSnapshotPromise: Promise<AiBriefSnapshot | null> | null = null
    let isDisposed = false
    let promptLibrarySeq = 0
    let promptMutationSeq = 0
    let loadedPromptSchemaKey: string | null = null
    let inFlightPromptLibraryPromise: Promise<readonly AiPromptTemplateSchema[]> | null = null
    let inFlightPromptLibrarySchemaKey: string | null = null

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

    const canCopyBrief = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canSummarize.value &&
                s.ai?.copyable_brief &&
                s.capabilities.ai_copyable_brief,
        )
    })

    const canAttachBriefSnapshot = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canCopyBrief.value &&
                s.capabilities.shareable_snapshots &&
                options.endpoints.value.set &&
                options.createBriefSnapshot,
        )
    })

    const canVoiceInput = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.voice_input === true &&
                s.capabilities.ai_voice_input === true,
        )
    })

    const canPromptLibrary = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.prompt_library?.enabled &&
                s.capabilities.ai_prompt_library &&
                options.endpoints.value.ai_prompts &&
                (canQuery.value || canSummarize.value),
        )
    })

    const canSavePrompts = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canPromptLibrary.value && s.ai?.prompt_library?.can_save)
    })

    const canSharePrompts = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(canSavePrompts.value && s.ai?.prompt_library?.can_share)
    })

    const currentSchemaSignature = computed<string>(() => {
        if (options.schemaHash) {
            return options.schemaHash.value
        }
        const s = options.schema.value
        const ep = options.endpoints.value
        return JSON.stringify({
            name: s.name,
            version: s.schema_version,
            ai_prompts: ep.ai_prompts ?? null,
            cap: Boolean(s.capabilities.ai_prompt_library),
            pl: s.ai?.prompt_library ?? null,
        })
    })

    function formatAiError(
        err: unknown,
        budgetInfo?: AiBudgetExceededInfo | null,
    ): string {
        const s = options.schema.value
        const t = options.pluginTranslator

        if (err instanceof TableHttpError) {
            if (err.status === 422) {
                const firstErrors = Object.values(err.errors)[0]
                if (typeof firstErrors?.[0] === 'string' && firstErrors[0].trim() !== '') {
                    return firstErrors[0]
                }
            }

            if (err.isTokenBudgetExceeded) {
                const info =
                    budgetInfo !== undefined
                        ? budgetInfo
                        : extractBudgetExceededInfo(err, s)
                const key = info?.scope
                    ? `ai.token_budget_exceeded_${info.scope}`
                    : 'ai.token_budget_exceeded'
                if (info?.formattedResetAt) {
                    return translate(s, t, key, { reset_at: info.formattedResetAt })
                }
                return translate(s, t, `${key}_no_reset`)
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

    function resolveAiFailure(err: unknown): {
        budgetInfo: AiBudgetExceededInfo | null
        primaryMessage: string
        detail: string | null
    } {
        const budgetInfo = extractBudgetExceededInfo(err, options.schema.value)
        const primaryMessage = formatAiError(err, budgetInfo)
        return {
            budgetInfo,
            primaryMessage,
            detail: formatAiErrorDetail(err, primaryMessage),
        }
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

    function abortPromptLibraryRequest(): void {
        promptLibrarySeq++
        inFlightPromptLibraryPromise = null
        inFlightPromptLibrarySchemaKey = null
        if (promptLibraryController !== null) {
            promptLibraryController.abort()
            promptLibraryController = null
        }
    }

    function abortPromptMutationRequest(): void {
        promptMutationSeq++
        if (promptMutationController !== null) {
            promptMutationController.abort()
            promptMutationController = null
        }
    }

    watch(
        [canPromptLibrary, currentSchemaSignature],
        ([enabled, nextSig]) => {
            if (!enabled) {
                abortPromptLibraryRequest()
                abortPromptMutationRequest()
                loadedPromptSchemaKey = null
                promptTemplates.value = []
                promptOwnedCount.value = 0
                activePromptTemplateId.value = null
                promptLibraryError.value = null
                promptLibraryStatus.value = 'idle'
                return
            }
            if (loadedPromptSchemaKey !== null && loadedPromptSchemaKey !== nextSig) {
                abortPromptLibraryRequest()
                loadedPromptSchemaKey = null
                promptLibraryStatus.value = 'idle'
            }
        },
        { flush: 'sync' },
    )

    async function executeAiQueryRequest(
        endpoint: string,
        body: AiQueryRequestPayload,
        mergeMode: 'merge' | 'replace',
        seq: number,
        controller: AbortController,
    ): Promise<AiQueryProposalResponse | null> {
        lastProposalMergeMode = mergeMode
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
            queryBudgetExceeded.value = null
            queryStatus.value = 'proposal'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            proposal.value = null
            queryBudgetExceeded.value = failure.budgetInfo
            queryError.value = failure.primaryMessage
            queryErrorDetail.value = failure.detail
            queryStatus.value = 'error'
            options.onError?.(errObj)
            return null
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

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        excludedChipKeys.value = new Set()

        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
        }

        return executeAiQueryRequest(endpoint, body, mergeMode, seq, controller)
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
        queryBudgetExceeded.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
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
        queryBudgetExceeded.value = null
        queryStatus.value = 'idle'

        options.applyQueryState(restored)
    }

    async function executeAiSummaryRequest(
        endpoint: string,
        body: AiSummaryRequestPayload,
        seq: number,
        controller: AbortController,
    ): Promise<AiSummaryResponse | null> {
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
            const nextStateKey = serializeQueryStateKey(body.state)
            if (briefSnapshot.value?.stateKey !== nextStateKey) {
                clearBriefSnapshot()
            }
            summaryQueryState.value = body.state
            summary.value = response.data
            summaryError.value = null
            summaryErrorDetail.value = null
            summaryBudgetExceeded.value = null
            summaryStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            summaryBudgetExceeded.value = failure.budgetInfo
            summaryError.value = failure.primaryMessage
            summaryErrorDetail.value = failure.detail
            summaryStatus.value = 'error'
            options.onError?.(errObj)
            return null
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
        summaryBudgetExceeded.value = null

        const frozenState = toNonPaginatedQueryState(options.queryState.value)
        const trimmedFocus = focusPrompt?.trim()
        const body: AiSummaryRequestPayload = {
            state: frozenState,
            ...(trimmedFocus ? { prompt: trimmedFocus } : {}),
        }

        return executeAiSummaryRequest(endpoint, body, seq, controller)
    }

    function clearBriefSnapshot(): void {
        briefSnapshotSeq++
        inflightSnapshotStateKey = null
        inflightSnapshotPromise = null
        briefSnapshot.value = null
        briefSnapshotStatus.value = 'idle'
        briefSnapshotError.value = null
    }

    function clearAiSummary(): void {
        abortSummaryRequest()
        summary.value = null
        summaryQueryState.value = null
        summaryError.value = null
        summaryErrorDetail.value = null
        summaryBudgetExceeded.value = null
        summaryStatus.value = 'idle'
        clearBriefSnapshot()
    }

    async function ensureBriefSnapshot(): Promise<AiBriefSnapshot | null> {
        const frozenState = summaryQueryState.value
        if (
            isDisposed ||
            !canAttachBriefSnapshot.value ||
            !frozenState ||
            !options.createBriefSnapshot
        ) {
            return null
        }

        const stateKey = serializeQueryStateKey(frozenState)
        if (briefSnapshot.value?.stateKey === stateKey) {
            return briefSnapshot.value
        }

        if (inflightSnapshotPromise !== null && inflightSnapshotStateKey === stateKey) {
            return inflightSnapshotPromise
        }

        const seq = ++briefSnapshotSeq
        inflightSnapshotStateKey = stateKey
        briefSnapshotStatus.value = 'creating'
        briefSnapshotError.value = null

        const createPromise = (async (): Promise<AiBriefSnapshot | null> => {
            try {
                const response = await options.createBriefSnapshot!(frozenState)
                if (isDisposed || seq !== briefSnapshotSeq) {
                    return null
                }

                if (!response) {
                    briefSnapshotStatus.value = 'error'
                    briefSnapshotError.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.brief_snapshot_error',
                    )
                    return null
                }

                const validUrl = validateSnapshotResponseUrl(
                    response.url,
                    options.schema.value.url_param_prefix,
                )
                if (!validUrl || !SAFE_SNAPSHOT_ID_RE.test(response.snapshot_id)) {
                    briefSnapshotStatus.value = 'error'
                    briefSnapshotError.value = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.brief_snapshot_error',
                    )
                    return null
                }

                const created: AiBriefSnapshot = {
                    snapshotId: response.snapshot_id,
                    url: validUrl,
                    expiresAt: response.expires_at ?? null,
                    ttlDays:
                        response.ttl_days ??
                        options.schema.value.ai?.snapshot_ttl_days ??
                        null,
                    stateKey,
                }
                briefSnapshot.value = created
                briefSnapshotStatus.value = 'ready'
                briefSnapshotError.value = null
                return created
            } catch (err) {
                if (isDisposed || seq !== briefSnapshotSeq) {
                    return null
                }
                briefSnapshotStatus.value = 'error'
                briefSnapshotError.value =
                    err instanceof Error && err.message.trim() !== ''
                        ? err.message
                        : translate(
                              options.schema.value,
                              options.pluginTranslator,
                              'ai.brief_snapshot_error',
                          )
                return null
            } finally {
                if (seq === briefSnapshotSeq && inflightSnapshotStateKey === stateKey) {
                    inflightSnapshotPromise = null
                    inflightSnapshotStateKey = null
                }
            }
        })()

        inflightSnapshotPromise = createPromise
        return createPromise
    }

    function recordBriefCopy(format: AiBriefFormat, snapshot: AiBriefSnapshot | null): void {
        if (
            !canCopyBrief.value ||
            options.schema.value.ai?.copyable_brief_audit !== true ||
            !options.auditBriefCopy
        ) {
            return
        }
        options.auditBriefCopy({
            format,
            includedSnapshot: snapshot !== null,
            snapshotId: snapshot?.snapshotId ?? null,
        })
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
        importAssistBudgetExceeded.value = null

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
            importAssistBudgetExceeded.value = null
            importAssistStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const failure = resolveAiFailure(err)
            importAssistBudgetExceeded.value = failure.budgetInfo
            importAssistError.value = failure.primaryMessage
            importAssistErrorDetail.value = failure.detail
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

    function buildPromptItemUrl(templateId: string): string | null {
        const template = options.endpoints.value.ai_prompt_item
        if (!template) {
            return null
        }
        return template.replace(/\{promptId\}|%7BpromptId%7D/gi, encodeURIComponent(templateId))
    }

    async function loadPromptLibrary(
        force = false,
    ): Promise<readonly AiPromptTemplateSchema[]> {
        const endpoint = options.endpoints.value.ai_prompts
        if (!canPromptLibrary.value || !endpoint) {
            return []
        }

        const sig = currentSchemaSignature.value
        if (!force && loadedPromptSchemaKey === sig && promptLibraryStatus.value === 'ready') {
            return promptTemplates.value
        }

        if (
            !force &&
            inFlightPromptLibraryPromise !== null &&
            inFlightPromptLibrarySchemaKey === sig
        ) {
            return inFlightPromptLibraryPromise
        }

        abortPromptLibraryRequest()
        const seq = promptLibrarySeq
        const controller = new AbortController()
        promptLibraryController = controller

        promptLibraryStatus.value = 'loading'
        promptLibraryError.value = null

        const requestPromise = (async (): Promise<readonly AiPromptTemplateSchema[]> => {
            try {
                const response = await options.httpClient.request<AiPromptLibraryListResponse>({
                    url: endpoint,
                    method: 'GET',
                    signal: controller.signal,
                })

                if (seq !== promptLibrarySeq || controller.signal.aborted) {
                    return promptTemplates.value
                }

                promptLibraryController = null
                loadedPromptSchemaKey = sig
                promptTemplates.value = sortPromptTemplatesList(response.data.prompts)
                promptOwnedCount.value = response.data.owned_count
                promptLibraryError.value = null
                promptLibraryStatus.value = 'ready'

                if (
                    activePromptTemplateId.value !== null &&
                    !promptTemplates.value.some((tpl) => tpl.id === activePromptTemplateId.value)
                ) {
                    activePromptTemplateId.value = null
                }

                return promptTemplates.value
            } catch (err) {
                if (isAbortError(err) || seq !== promptLibrarySeq || controller.signal.aborted) {
                    return promptTemplates.value
                }

                promptLibraryController = null
                const errObj = err instanceof Error ? err : new Error(String(err))
                promptLibraryError.value = formatAiError(err)
                promptLibraryStatus.value = 'error'
                options.onError?.(errObj)
                return promptTemplates.value
            } finally {
                if (seq === promptLibrarySeq) {
                    inFlightPromptLibraryPromise = null
                    inFlightPromptLibrarySchemaKey = null
                }
            }
        })()

        inFlightPromptLibraryPromise = requestPromise
        inFlightPromptLibrarySchemaKey = sig
        return requestPromise
    }

    function selectPromptTemplate(templateId: string | null): void {
        activePromptTemplateId.value = templateId
    }

    async function runPromptTemplate(
        template: AiPromptTemplateSchema,
        params: Record<string, string | number | null>,
        requestOptions?: { mergeMode?: 'merge' | 'replace' | undefined },
    ): Promise<AiQueryProposalResponse | AiSummaryResponse | null> {
        if (template.target === 'summarize') {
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
            summaryBudgetExceeded.value = null

            const { validatePromptParams } = await import('../utils/aiPromptTemplates')
            if (seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            const maxPromptLength = options.schema.value.ai?.max_prompt_length ?? 500
            const validation = validatePromptParams(template, params, maxPromptLength)
            if (!validation.valid) {
                summaryController = null
                const firstErr =
                    Object.values(validation.errors)[0] ??
                    translate(options.schema.value, options.pluginTranslator, 'errors.generic')
                summaryError.value = firstErr
                summaryErrorDetail.value = null
                summaryStatus.value = 'error'
                return null
            }

            const body: AiSummaryRequestPayload = {
                state: toNonPaginatedQueryState(options.queryState.value),
                template_id: template.id,
                template_params: sanitizeTemplateParamsObject(params),
            }
            return executeAiSummaryRequest(endpoint, body, seq, controller)
        }

        const endpoint = options.endpoints.value.ai_query
        if (!canQuery.value || !endpoint) {
            return null
        }

        abortQueryRequest()
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ??
            template.merge_mode ??
            options.schema.value.ai?.merge_mode ??
            'merge'

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        excludedChipKeys.value = new Set()

        const { validatePromptParams } = await import('../utils/aiPromptTemplates')
        if (seq !== querySeq || controller.signal.aborted) {
            return null
        }

        const maxPromptLength = options.schema.value.ai?.max_prompt_length ?? 500
        const validation = validatePromptParams(template, params, maxPromptLength)
        if (!validation.valid) {
            queryController = null
            const firstErr =
                Object.values(validation.errors)[0] ??
                translate(options.schema.value, options.pluginTranslator, 'errors.generic')
            proposal.value = null
            queryError.value = firstErr
            queryErrorDetail.value = null
            queryStatus.value = 'error'
            return null
        }

        prompt.value = validation.rendered
        const body: AiQueryRequestPayload = {
            template_id: template.id,
            template_params: sanitizeTemplateParamsObject(params),
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
        }
        return executeAiQueryRequest(endpoint, body, mergeMode, seq, controller)
    }

    async function savePromptTemplate(
        payload: AiPromptSavePayload,
    ): Promise<AiPromptTemplateSchema | null> {
        const endpoint = options.endpoints.value.ai_prompts
        if (!canSavePrompts.value || !endpoint) {
            return null
        }
        if (hasDangerousPayloadKeys(payload)) {
            promptLibraryError.value = 'Invalid parameter key.'
            return null
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptMutationResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const created = response.data.prompt
            promptTemplates.value = sortPromptTemplatesList([
                ...promptTemplates.value.filter((item) => item.id !== created.id),
                created,
            ])
            promptOwnedCount.value += 1
            promptLibraryStatus.value = 'ready'
            return created
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return null
        }
    }

    async function updatePromptTemplate(
        templateId: string,
        payload: Partial<AiPromptSavePayload>,
    ): Promise<AiPromptTemplateSchema | null> {
        const endpoint = buildPromptItemUrl(templateId)
        if (!canPromptLibrary.value || !endpoint) {
            return null
        }
        if (hasDangerousPayloadKeys(payload)) {
            promptLibraryError.value = 'Invalid parameter key.'
            return null
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptMutationResponse>({
                url: endpoint,
                method: 'PATCH',
                body: payload,
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const updated = response.data.prompt
            promptTemplates.value = sortPromptTemplatesList(
                promptTemplates.value.some((item) => item.id === updated.id)
                    ? promptTemplates.value.map((item) =>
                          item.id === updated.id ? updated : item,
                      )
                    : [...promptTemplates.value, updated],
            )
            promptLibraryStatus.value = 'ready'
            return updated
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return null
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return null
        }
    }

    async function deletePromptTemplate(templateId: string): Promise<boolean> {
        const endpoint = buildPromptItemUrl(templateId)
        if (!canPromptLibrary.value || !endpoint) {
            return false
        }

        abortPromptMutationRequest()
        const seq = promptMutationSeq
        const controller = new AbortController()
        promptMutationController = controller
        promptLibraryError.value = null

        try {
            const response = await options.httpClient.request<AiPromptDeleteResponse>({
                url: endpoint,
                method: 'DELETE',
                signal: controller.signal,
            })

            if (seq !== promptMutationSeq || controller.signal.aborted) {
                return false
            }

            promptMutationController = null
            const deletedId = response.data.deleted_id || templateId
            const existing = promptTemplates.value.find((item) => item.id === deletedId)
            promptTemplates.value = promptTemplates.value.filter(
                (item) => item.id !== deletedId,
            )
            if (activePromptTemplateId.value === deletedId) {
                activePromptTemplateId.value = null
            }
            if (existing && existing.source !== 'code') {
                promptOwnedCount.value = Math.max(0, promptOwnedCount.value - 1)
            }
            return true
        } catch (err) {
            if (isAbortError(err) || seq !== promptMutationSeq || controller.signal.aborted) {
                return false
            }

            promptMutationController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            promptLibraryError.value = formatAiError(err)
            options.onError?.(errObj)
            return false
        }
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortPromptLibraryRequest()
        abortPromptMutationRequest()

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
        if (promptLibraryStatus.value === 'loading') {
            promptLibraryStatus.value = loadedPromptSchemaKey !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        isDisposed = true
        briefSnapshotSeq++
        inflightSnapshotPromise = null
        inflightSnapshotStateKey = null
        cancelAiRequests()
    })

    return {
        canQuery,
        canSummarize,
        canImportAssist,
        canCopyBrief,
        canAttachBriefSnapshot,
        canVoiceInput,
        canPromptLibrary,
        canSavePrompts,
        canSharePrompts,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        queryError: queryError as Readonly<Ref<string | null>>,
        queryErrorDetail: queryErrorDetail as Readonly<Ref<string | null>>,
        queryBudgetExceeded: queryBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        summaryStatus: summaryStatus as Readonly<Ref<AiAsyncStatus>>,
        summary: summary as Readonly<Ref<AiSummaryResponse | null>>,
        summaryQueryState: summaryQueryState as Readonly<Ref<NonPaginatedTableQueryState | null>>,
        summaryError: summaryError as Readonly<Ref<string | null>>,
        summaryErrorDetail: summaryErrorDetail as Readonly<Ref<string | null>>,
        briefSnapshot: briefSnapshot as Readonly<Ref<AiBriefSnapshot | null>>,
        briefSnapshotStatus: briefSnapshotStatus as Readonly<
            Ref<'idle' | 'creating' | 'ready' | 'error'>
        >,
        briefSnapshotError: briefSnapshotError as Readonly<Ref<string | null>>,
        summaryBudgetExceeded: summaryBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        importAssistStatus: importAssistStatus as Readonly<Ref<AiAsyncStatus>>,
        importAssist: importAssist as Readonly<Ref<AiImportAssistResponse | null>>,
        importAssistError: importAssistError as Readonly<Ref<string | null>>,
        importAssistErrorDetail: importAssistErrorDetail as Readonly<Ref<string | null>>,
        importAssistBudgetExceeded:
            importAssistBudgetExceeded as Readonly<Ref<AiBudgetExceededInfo | null>>,
        promptLibraryStatus: promptLibraryStatus as Readonly<Ref<AiAsyncStatus>>,
        promptTemplates: promptTemplates as Readonly<Ref<readonly AiPromptTemplateSchema[]>>,
        promptLibraryError: promptLibraryError as Readonly<Ref<string | null>>,
        promptOwnedCount: promptOwnedCount as Readonly<Ref<number>>,
        activePromptTemplateId: activePromptTemplateId as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        applyAiProposal,
        discardAiProposal,
        undoLastAiQuery,
        requestAiSummary,
        clearAiSummary,
        ensureBriefSnapshot,
        clearBriefSnapshot,
        recordBriefCopy,
        requestAiImportAssist,
        applyAiImportSuggestions,
        loadPromptLibrary,
        selectPromptTemplate,
        runPromptTemplate,
        savePromptTemplate,
        updatePromptTemplate,
        deletePromptTemplate,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

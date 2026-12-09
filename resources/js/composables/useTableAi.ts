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
    AiChartSnapshot,
    AiQueryStatus,
    ComposedAiChartEntry,
    RowDrillDownAppliedSummary,
    RowDrillDownUndoSnapshot,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { FilterValue, NonPaginatedTableQueryState, TableQueryState } from '../types/state'
import type {
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiApprovalTriageRequestPayload,
    AiApprovalTriageResponse,
    AiBriefFormat,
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

export function useTableAi<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseTableAiOptions<TCells>): UseTableAiReturn<TCells> {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse<TCells> | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const previousRowDrillDownSnapshot = shallowRef<RowDrillDownUndoSnapshot<TCells> | null>(null)
    const previousChartSnapshot = shallowRef<AiChartSnapshot | null>(null)
    const stagedChartFilters = shallowRef<Record<string, FilterValue>>({})
    const chartPreviewStatus = shallowRef<'idle' | 'loading' | 'error'>('idle')
    const chartPreviewOverride = shallowRef<AiChartResolveResponse | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const lastAppliedDrillDownSummary = shallowRef<RowDrillDownAppliedSummary | null>(null)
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

    const triageStatus = shallowRef<AiAsyncStatus>('idle')
    const triage = shallowRef<AiApprovalTriageResponse | null>(null)
    const triageError = shallowRef<string | null>(null)
    const triageErrorDetail = shallowRef<string | null>(null)
    const lastAppliedTriageChipId = shallowRef<string | null>(null)
    const triageHandoffNotice = shallowRef<string | null>(null)

    const diagnosticStatus = shallowRef<AiAsyncStatus>('idle')
    const diagnosticResult = shallowRef<AiDiagnosticResponse | null>(null)
    const diagnosticError = shallowRef<string | null>(null)
    const diagnosticErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let queryController: AbortController | null = null
    let previewController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let triageController: AbortController | null = null
    let handoffController: AbortController | null = null
    let diagnosticController: AbortController | null = null
    const resolveControllers = new Map<string, { controller: AbortController; seq: number }>()
    let promptLibraryController: AbortController | null = null
    let promptMutationController: AbortController | null = null
    let querySeq = 0
    let previewSeq = 0
    let summarySeq = 0
    let importSeq = 0
    let applySeq = 0
    let triageSeq = 0
    let handoffSeq = 0
    let diagnosticSeq = 0
    let briefSnapshotSeq = 0
    let inflightSnapshotStateKey: string | null = null
    let inflightSnapshotPromise: Promise<AiBriefSnapshot | null> | null = null
    let isDisposed = false
    let promptLibrarySeq = 0
    let promptMutationSeq = 0
    let loadedPromptSchemaKey: string | null = null
    let inFlightPromptLibraryPromise: Promise<readonly AiPromptTemplateSchema[]> | null = null
    let inFlightPromptLibrarySchemaKey: string | null = null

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

    function abortDiagnosticRequest(): void {
        diagnosticSeq++
        if (diagnosticController !== null) {
            diagnosticController.abort()
            diagnosticController = null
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
        abortPreviewRequest()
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
        previousChartSnapshot.value = null
        lastAppliedExplanation.value = applyOptions.explanation
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = applyOptions.triageChipId
        triageHandoffNotice.value = null
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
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
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        lastProposalMergeMode = mergeMode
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
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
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
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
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
    ): Promise<AiQueryProposalResponse<TCells> | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canOpenAssistant.value || !endpoint) {
            return null
        }

        abortQueryRequest()
        abortPreviewRequest()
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
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}

        const linkedTables = linkedTargetTables.value.slice(0, 10)
        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(canRowDrillDown.value && linkedTables.length > 0
                ? { linked_tables: linkedTables }
                : {}),
        }

        return executeAiQueryRequest(endpoint, body, mergeMode, seq, controller)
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

    async function applyAiProposal(): Promise<void> {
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

        const drillDownProposal = currentProposal.row_drill_down ?? null
        const drillDownTarget =
            drillDownProposal?.matched && drillDownProposal.target
                ? drillDownProposal.target
                : null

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

        if (!hasEffectiveQueryPatch && drillDownTarget === null && activeChartEntry === null) {
            return
        }

        const currentSeq = ++applySeq
        abortPreviewRequest()
        const currentState = options.queryState.value
        const stateSnapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        const defaultTab = options.schema.value.tabs[0]?.key ?? null

        let appliedPatch: Partial<TableQueryState> | null = null
        if (hasEffectiveQueryPatch) {
            appliedPatch = buildAppliedPatch(
                currentProposal.patch,
                stateSnapshot,
                excluded,
                mergeMode,
                options.schema.value.default_sort,
                defaultTab,
            )
            if (hasStagedFilters) {
                appliedPatch.filters = cleanFilterMap({
                    ...(appliedPatch.filters ?? stateSnapshot.filters),
                    ...stagedFilters,
                })
            }
        }

        const drillDownSnapshot =
            drillDownTarget !== null
                ? (options.captureRowDrillDownSnapshot?.() ?? null)
                : null

        const initialLinkedLabels = drillDownTarget
            ? drillDownTarget.linked_tables.map((entry) => entry.label)
            : []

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

        previousStateSnapshot.value = hasEffectiveQueryPatch ? stateSnapshot : null
        previousRowDrillDownSnapshot.value = drillDownSnapshot
        previousChartSnapshot.value = capturedPrevCharts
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
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = 'applied'

        if (appliedPatch !== null) {
            options.applyQueryState(appliedPatch)
        }
        if (nextChartSnapshot !== null && options.applyChartSnapshot) {
            options.applyChartSnapshot(nextChartSnapshot)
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
        abortPreviewRequest()
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value =
            previousStateSnapshot.value !== null ||
            previousRowDrillDownSnapshot.value !== null ||
            previousChartSnapshot.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const snapshot = previousStateSnapshot.value
        const drillDownSnapshot = previousRowDrillDownSnapshot.value
        const chartSnapshot = previousChartSnapshot.value
        if (!snapshot && !drillDownSnapshot && !chartSnapshot) {
            return
        }

        applySeq++
        abortPreviewRequest()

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
        previousChartSnapshot.value = null
        lastAppliedExplanation.value = null
        lastAppliedDrillDownSummary.value = null
        lastAppliedTriageChipId.value = null
        triageHandoffNotice.value = null
        proposal.value = null
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryBudgetExceeded.value = null
        queryStatus.value = 'idle'

        if (drillDownSnapshot) {
            options.restoreRowDrillDownSnapshot?.(drillDownSnapshot)
        }
        if (restored) {
            options.applyQueryState(restored)
        }
        if (chartSnapshot && options.applyChartSnapshot) {
            options.applyChartSnapshot({
                composedCharts: [...chartSnapshot.composedCharts],
                isChartsExpanded: chartSnapshot.isChartsExpanded,
            })
        }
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
            applySeq++
            abortPreviewRequest()
            const snapshot = cloneQueryState(options.queryState.value)
            const nextPatch = buildDiagnosticQueryPatch(remediation.query_patch, snapshot)

            previousStateSnapshot.value = snapshot
            previousRowDrillDownSnapshot.value = null
            previousChartSnapshot.value = null
            lastAppliedExplanation.value = remediation.label
            lastAppliedDrillDownSummary.value = null
            lastAppliedTriageChipId.value = null
            triageHandoffNotice.value = null
            proposal.value = null
            chartPreviewOverride.value = null
            chartPreviewStatus.value = 'idle'
            stagedChartFilters.value = {}
            excludedChipKeys.value = new Set()
            queryError.value = null
            queryErrorDetail.value = null
            queryBudgetExceeded.value = null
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
    ): Promise<AiQueryProposalResponse<TCells> | AiSummaryResponse | null> {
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
        if (!canOpenAssistant.value || !endpoint) {
            return null
        }

        abortQueryRequest()
        abortPreviewRequest()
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
        chartPreviewOverride.value = null
        chartPreviewStatus.value = 'idle'
        stagedChartFilters.value = {}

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
        const linkedTables = linkedTargetTables.value.slice(0, 10)
        const body: AiQueryRequestPayload = {
            template_id: template.id,
            template_params: sanitizeTemplateParamsObject(params),
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(canRowDrillDown.value && linkedTables.length > 0
                ? { linked_tables: linkedTables }
                : {}),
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
        abortPreviewRequest()
        abortAllChartResolves()
        abortSummaryRequest()
        abortImportRequest()
        abortTriageRequest()
        abortHandoffRequest()
        abortDiagnosticRequest()
        abortPromptLibraryRequest()
        abortPromptMutationRequest()

        if (chartPreviewStatus.value === 'loading') {
            chartPreviewStatus.value = 'idle'
        }
        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null ||
                        previousRowDrillDownSnapshot.value !== null ||
                        previousChartSnapshot.value !== null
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
        if (diagnosticStatus.value === 'loading') {
            diagnosticStatus.value = diagnosticResult.value !== null ? 'ready' : 'idle'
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
        canRowDrillDown,
        canOpenAssistant,
        canChartComposer,
        canSummarize,
        canImportAssist,
        canTriageApprovals,
        canDiagnose,
        linkedTargetTables,
        canCopyBrief,
        canAttachBriefSnapshot,
        canVoiceInput,
        canPromptLibrary,
        canSavePrompts,
        canSharePrompts,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse<TCells> | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        previousRowDrillDownSnapshot: previousRowDrillDownSnapshot as Readonly<
            Ref<RowDrillDownUndoSnapshot<TCells> | null>
        >,
        previousChartSnapshot: previousChartSnapshot as Readonly<Ref<AiChartSnapshot | null>>,
        stagedChartFilters: stagedChartFilters as Readonly<Ref<Record<string, FilterValue>>>,
        chartPreviewStatus: chartPreviewStatus as Readonly<Ref<'idle' | 'loading' | 'error'>>,
        chartPreviewOverride: chartPreviewOverride as Readonly<Ref<AiChartResolveResponse | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        lastAppliedDrillDownSummary: lastAppliedDrillDownSummary as Readonly<
            Ref<RowDrillDownAppliedSummary | null>
        >,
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
        triageStatus: triageStatus as Readonly<Ref<AiAsyncStatus>>,
        triage: triage as Readonly<Ref<AiApprovalTriageResponse | null>>,
        triageError: triageError as Readonly<Ref<string | null>>,
        triageErrorDetail: triageErrorDetail as Readonly<Ref<string | null>>,
        lastAppliedTriageChipId: lastAppliedTriageChipId as Readonly<Ref<string | null>>,
        triageHandoffNotice: triageHandoffNotice as Readonly<Ref<string | null>>,
        diagnosticStatus: diagnosticStatus as Readonly<Ref<AiAsyncStatus>>,
        diagnosticResult: diagnosticResult as Readonly<Ref<AiDiagnosticResponse | null>>,
        diagnosticError: diagnosticError as Readonly<Ref<string | null>>,
        diagnosticErrorDetail: diagnosticErrorDetail as Readonly<Ref<string | null>>,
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
        updateProposedChartSpec,
        resolveChartForState,
        requestAiSummary,
        clearAiSummary,
        ensureBriefSnapshot,
        clearBriefSnapshot,
        recordBriefCopy,
        requestAiImportAssist,
        applyAiImportSuggestions,
        requestApprovalTriage,
        applyApprovalTriageChip,
        handoffApprovalTriageToBulkReview,
        clearApprovalTriage,
        diagnoseMissingRecord,
        diagnoseActionEligibility,
        diagnosePrompt,
        applyDiagnosticRemediation,
        clearDiagnostics,
        loadPromptLibrary,
        selectPromptTemplate,
        runPromptTemplate,
        savePromptTemplate,
        updatePromptTemplate,
        deletePromptTemplate,
        cancelAiRequests,
    }
}

export { buildProposalChipKey, hasNonEmptyQueryPatch }

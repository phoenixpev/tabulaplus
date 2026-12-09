import { computed, onScopeDispose, shallowRef, type Ref } from 'vue'
import { translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    sanitizeViewOptions,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import type {
    AiAsyncStatus,
    AiQueryStatus,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiAlertPrefill,
    AiExportPrefill,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiProposedChip,
    AiQueryIntent,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSchedulePrefill,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiWorkflowPrefill,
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

const DATE_PAGINATED_VIEW_KEYS = new Set(['calendar', 'timeline', 'gantt'])
const DATE_PAGINATED_COMPONENTS = new Set([
    'tabula:view-calendar',
    'tabula:view-timeline',
    'tabula:view-gantt',
])

export function isViewModeDatePaginated(
    schema: Pick<TableSchema, 'view_modes'>,
    modeKey: string | null | undefined,
): boolean {
    const resolvedKey =
        modeKey && modeKey !== ''
            ? modeKey
            : schema.view_modes.find((mode) => mode.default)?.key ??
              schema.view_modes[0]?.key ??
              'table'

    const matched = schema.view_modes.find((mode) => mode.key === resolvedKey)
    if (matched?.date_paginated === false || matched?.props?.['date_paginated'] === false) {
        return false
    }
    if (matched?.date_paginated === true || matched?.props?.['date_paginated'] === true) {
        return true
    }

    return (
        DATE_PAGINATED_VIEW_KEYS.has(resolvedKey) ||
        (matched?.component !== undefined && DATE_PAGINATED_COMPONENTS.has(matched.component))
    )
}

function buildProposalChipKey(chip: Pick<AiProposedChip, 'type' | 'key'>): string {
    return `${chip.type}:${chip.key}`
}

export function findExcludedModeChip(
    chips: readonly AiProposedChip[],
    excluded: ReadonlySet<string>,
): AiProposedChip | null {
    return (
        chips.find((chip) => chip.type === 'mode' && excluded.has(buildProposalChipKey(chip))) ??
        null
    )
}

export function isProposalChipDisabledByExcludedMode(
    chip: AiProposedChip,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    if (!excludedModeChip) {
        return false
    }
    if (chip.type === 'view_option') {
        const optionMode = chip.meta?.mode
        return optionMode === undefined || optionMode === excludedModeChip.key
    }
    if (chip.type === 'date_window') {
        return !currentModeIsDatePaginated
    }
    return false
}

export function isProposalChipEffectivelyExcluded(
    chip: AiProposedChip,
    excluded: ReadonlySet<string>,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    return (
        excluded.has(buildProposalChipKey(chip)) ||
        isProposalChipDisabledByExcludedMode(chip, excludedModeChip, currentModeIsDatePaginated)
    )
}

function buildAppliedPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    schema: TableSchema,
): Partial<TableQueryState> {
    const defaultSort = schema.default_sort
    const defaultTab = schema.tabs[0]?.key ?? null
    const hasModePatch = patch.mode !== undefined
    const modeExcluded = hasModePatch && excluded.has(`mode:${patch.mode}`)
    const modeApplied = hasModePatch && !modeExcluded
    const effectiveMode = modeApplied && patch.mode !== undefined ? patch.mode : snapshot.mode
    const modeIsSwitching = modeApplied && patch.mode !== snapshot.mode
    const effectiveModeIsDatePaginated = isViewModeDatePaginated(schema, effectiveMode)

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
                  ...(snapshot.view_options !== undefined && !modeExcluded
                      ? { view_options: {} }
                      : {}),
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

    if (modeApplied && patch.mode !== undefined) {
        nextPatch.mode = patch.mode
    }

    if (patch.per_page !== undefined && !modeExcluded) {
        nextPatch.per_page = patch.per_page
    }

    const shouldClearStaleDates =
        modeIsSwitching &&
        !effectiveModeIsDatePaginated &&
        (snapshot.date_start !== undefined ||
            snapshot.date_end !== undefined ||
            snapshot.date_period !== undefined ||
            isViewModeDatePaginated(schema, snapshot.mode))

    if (shouldClearStaleDates) {
        nextPatch.date_start = null
        nextPatch.date_end = null
        nextPatch.date_period = null
    } else if (!(modeExcluded && !effectiveModeIsDatePaginated)) {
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

    if (!modeExcluded) {
        if (patch.view_options !== undefined) {
            const sanitizedIncoming = sanitizeViewOptions(patch.view_options)
            const keptOptions: Record<string, string | number | boolean | null> = {}
            if (sanitizedIncoming) {
                for (const [optKey, optVal] of Object.entries(sanitizedIncoming)) {
                    if (!excluded.has(`view_option:${optKey}`)) {
                        keptOptions[optKey] = optVal
                    }
                }
            }

            if (Object.keys(keptOptions).length > 0) {
                if (modeIsSwitching || mergeMode === 'replace') {
                    nextPatch.view_options = keptOptions
                } else {
                    const existingOptions = sanitizeViewOptions(snapshot.view_options) ?? {}
                    nextPatch.view_options = {
                        ...existingOptions,
                        ...keptOptions,
                    }
                }
            } else if (modeIsSwitching && snapshot.view_options !== undefined) {
                nextPatch.view_options = {}
            }
        } else if (modeIsSwitching && snapshot.view_options !== undefined) {
            nextPatch.view_options = {}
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
    const pendingExportPrefill = shallowRef<AiExportPrefill | null>(null)
    const pendingSchedulePrefill = shallowRef<AiSchedulePrefill | null>(null)
    const pendingAlertPrefill = shallowRef<AiAlertPrefill | null>(null)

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

    const canExportPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.export_prefill &&
                s.capabilities.ai_export_prefill &&
                s.capabilities.exports &&
                options.endpoints.value.ai_query,
        )
    })

    const canSchedulePrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.schedule_prefill &&
                s.capabilities.ai_schedule_prefill &&
                s.capabilities.scheduled_reports &&
                options.endpoints.value.ai_query,
        )
    })

    const canAlertPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.alert_prefill &&
                s.capabilities.ai_alert_prefill &&
                s.capabilities.table_alerts &&
                options.endpoints.value.ai_query,
        )
    })

    const canViewNavigation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.view_navigation === true &&
                s.capabilities.ai_view_navigation === true,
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

    function canSubmitWithIntent(intent?: AiQueryIntent): boolean {
        if (intent === undefined || intent === 'auto') {
            return (
                canQuery.value ||
                canExportPrefill.value ||
                canSchedulePrefill.value ||
                canAlertPrefill.value
            )
        }
        if (intent === 'query') {
            return canQuery.value
        }
        if (intent === 'export') {
            return canExportPrefill.value
        }
        if (intent === 'schedule') {
            return canSchedulePrefill.value
        }
        return canAlertPrefill.value
    }

    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            intent?: AiQueryIntent | undefined
        },
    ): Promise<AiQueryProposalResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canSubmitWithIntent(requestOptions?.intent) || !endpoint) {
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

        const rawState = toNonPaginatedQueryState(options.queryState.value)
        let requestState: Partial<TableQueryState> = rawState
        if (canViewNavigation.value) {
            // Omit stale SSR/page-load timestamp so PHP resolves relative dates in live timezone.
            const { now: _omittedNow, ...rest } = rawState
            requestState = rest
        }

        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: requestState,
            merge_mode: mergeMode,
            ...(requestOptions?.intent !== undefined ? { intent: requestOptions.intent } : {}),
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

    function hasApplicableQueryPatch(currentProposal: AiQueryProposalResponse): boolean {
        const hasPatchEntries = Object.values(currentProposal.patch).some(
            (value) => value !== undefined,
        )
        if (!hasPatchEntries) {
            return false
        }
        if (currentProposal.applied_chips.length === 0) {
            return true
        }
        const excluded = excludedChipKeys.value
        const excludedMode = findExcludedModeChip(currentProposal.applied_chips, excluded)
        const currentModeDatePaginated =
            excludedMode !== null
                ? isViewModeDatePaginated(options.schema.value, options.queryState.value.mode)
                : false

        return !currentProposal.applied_chips.every((chip) =>
            isProposalChipEffectivelyExcluded(
                chip,
                excluded,
                excludedMode,
                currentModeDatePaginated,
            ),
        )
    }

    function clearProposalUiState(nextStatus: AiQueryStatus): void {
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = nextStatus
    }

    function applyAiProposal(): void {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        if (!hasApplicableQueryPatch(currentProposal)) {
            clearProposalUiState(previousStateSnapshot.value !== null ? 'applied' : 'idle')
            return
        }

        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'

        const appliedPatch = buildAppliedPatch(
            currentProposal.patch,
            snapshot,
            excludedChipKeys.value,
            mergeMode,
            options.schema.value,
        )

        previousStateSnapshot.value = snapshot
        lastAppliedExplanation.value = currentProposal.explanation
        clearProposalUiState('applied')

        options.applyQueryState(appliedPatch)
    }

    function stageWorkflowPrefill(
        prefill: AiWorkflowPrefill | null | undefined,
    ): AiWorkflowPrefill | null {
        if (!prefill) {
            return null
        }
        if (prefill.kind === 'export' && prefill.export) {
            pendingExportPrefill.value = {
                ...prefill.export,
                ...(prefill.export.columns ? { columns: [...prefill.export.columns] } : {}),
            }
            return prefill
        }
        if (prefill.kind === 'schedule' && prefill.schedule) {
            pendingSchedulePrefill.value = {
                ...prefill.schedule,
                ...(prefill.schedule.columns ? { columns: [...prefill.schedule.columns] } : {}),
                cadence: { ...prefill.schedule.cadence },
                recipients: [...prefill.schedule.recipients],
            }
            return prefill
        }
        if (prefill.kind === 'alert' && prefill.alert) {
            pendingAlertPrefill.value = {
                ...prefill.alert,
                condition: { ...prefill.alert.condition },
                cadence: { ...prefill.alert.cadence },
                recipients: [...prefill.alert.recipients],
            }
            return prefill
        }
        return null
    }

    function applyAiProposalAndStagePrefill(): AiWorkflowPrefill | null {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return null
        }

        const staged = stageWorkflowPrefill(currentProposal.prefill)
        applyAiProposal()
        return staged
    }

    function clearPendingPrefill(kind?: 'export' | 'schedule' | 'alert'): void {
        if (kind === undefined || kind === 'export') {
            pendingExportPrefill.value = null
        }
        if (kind === undefined || kind === 'schedule') {
            pendingSchedulePrefill.value = null
        }
        if (kind === undefined || kind === 'alert') {
            pendingAlertPrefill.value = null
        }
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
        if (currentState.view_options !== undefined && snapshot.view_options === undefined) {
            restored.view_options = undefined
        } else if (snapshot.view_options !== undefined) {
            restored.view_options = { ...snapshot.view_options }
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

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()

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
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canSummarize,
        canImportAssist,
        canExportPrefill,
        canSchedulePrefill,
        canAlertPrefill,
        canViewNavigation,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        queryError: queryError as Readonly<Ref<string | null>>,
        queryErrorDetail: queryErrorDetail as Readonly<Ref<string | null>>,
        pendingExportPrefill: pendingExportPrefill as Readonly<Ref<AiExportPrefill | null>>,
        pendingSchedulePrefill: pendingSchedulePrefill as Readonly<Ref<AiSchedulePrefill | null>>,
        pendingAlertPrefill: pendingAlertPrefill as Readonly<Ref<AiAlertPrefill | null>>,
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
        applyAiProposal,
        applyAiProposalAndStagePrefill,
        clearPendingPrefill,
        discardAiProposal,
        undoLastAiQuery,
        requestAiSummary,
        clearAiSummary,
        requestAiImportAssist,
        applyAiImportSuggestions,
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

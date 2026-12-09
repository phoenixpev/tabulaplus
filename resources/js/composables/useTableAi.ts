import { computed, onScopeDispose, shallowRef, type Ref } from 'vue'
import type { ColumnOrderState, ColumnVisibilityState } from '@tanstack/vue-table'
import { translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import { mergeColumnOrder } from '../utils/columnPreferences'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import type {
    AiAsyncStatus,
    AiQueryStatus,
    AiUiSnapshot,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiProposedChip,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiUiPatch,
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

const UNSAFE_OBJECT_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

function buildProposalChipKey(chip: Pick<AiProposedChip, 'type' | 'key'>): string {
    return `${chip.type}:${chip.key}`
}

/** Returns true when at least one non-excluded query field remains in `patch`. */
function hasEffectiveQueryField(patch: AiQueryPatch, excluded: ReadonlySet<string>): boolean {
    if (patch.search !== undefined && !excluded.has('search:search')) {
        return true
    }
    if (
        patch.filters !== undefined &&
        Object.keys(patch.filters).some((key) => !excluded.has(`filter:${key}`))
    ) {
        return true
    }
    if (
        patch.sort !== undefined &&
        (patch.sort.length === 0 || patch.sort.some((clause) => !excluded.has(`sort:${clause.column}`)))
    ) {
        return true
    }
    if (patch.tab !== undefined && !(patch.tab !== null && excluded.has(`tab:${patch.tab}`))) {
        return true
    }
    if (
        patch.filter_presets !== undefined &&
        (patch.filter_presets.length === 0 ||
            patch.filter_presets.some((presetKey) => !excluded.has(`preset:${presetKey}`)))
    ) {
        return true
    }
    if (
        patch.group_by !== undefined &&
        !(patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`))
    ) {
        return true
    }
    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        return true
    }
    if (patch.per_page !== undefined) {
        return true
    }
    if (
        (patch.date_start !== undefined ||
            patch.date_end !== undefined ||
            patch.date_period !== undefined) &&
        !excluded.has('date_window:date_window')
    ) {
        return true
    }
    return false
}

/**
 * Resolves the next column visibility (and optional column order for a ColumnSet)
 * from an AI `ui_patch`, enforcing toggleable locks and the minimum-1-visible-column invariant.
 */
export function buildAppliedUiSnapshot(
    uiPatch: AiUiPatch | null | undefined,
    currentSnapshot: AiUiSnapshot,
    schema: TableSchema,
    excluded: ReadonlySet<string>,
): AiUiSnapshot | null {
    if (!uiPatch || !schema.capabilities.column_visibility) {
        return null
    }

    const colByKey = new Map(
        schema.columns
            .filter((col) => !UNSAFE_OBJECT_KEYS.has(col.key))
            .map((col) => [col.key, col]),
    )

    const colSetKey =
        typeof uiPatch.column_set === 'string' &&
        uiPatch.column_set !== '' &&
        !UNSAFE_OBJECT_KEYS.has(uiPatch.column_set) &&
        !excluded.has(`column_set:${uiPatch.column_set}`)
            ? uiPatch.column_set
            : null
    const matchedColSet =
        colSetKey !== null ? schema.column_sets.find((s) => s.key === colSetKey) : undefined

    const activeVisibleColumns =
        matchedColSet === undefined &&
        Array.isArray(uiPatch.visible_columns) &&
        !excluded.has('visible_columns:visible_columns')
            ? uiPatch.visible_columns.filter((k) => !UNSAFE_OBJECT_KEYS.has(k) && colByKey.has(k))
            : []

    const activeShow = Array.isArray(uiPatch.show_columns)
        ? uiPatch.show_columns.filter(
              (k) =>
                  !UNSAFE_OBJECT_KEYS.has(k) &&
                  !excluded.has(`show_column:${k}`) &&
                  colByKey.get(k)?.toggleable === true,
          )
        : []
    const activeShowSet = new Set(activeShow)

    const activeHide = Array.isArray(uiPatch.hide_columns)
        ? uiPatch.hide_columns.filter(
              (k) =>
                  !UNSAFE_OBJECT_KEYS.has(k) &&
                  !excluded.has(`hide_column:${k}`) &&
                  !activeShowSet.has(k) &&
                  colByKey.get(k)?.toggleable === true,
          )
        : []

    if (
        matchedColSet === undefined &&
        activeVisibleColumns.length === 0 &&
        activeShow.length === 0 &&
        activeHide.length === 0
    ) {
        return null
    }

    const nextVisibility: ColumnVisibilityState = {}
    for (const [key, value] of Object.entries(currentSnapshot.columnVisibility)) {
        if (!UNSAFE_OBJECT_KEYS.has(key) && typeof value === 'boolean') {
            nextVisibility[key] = value
        }
    }

    const baseVisibleSet =
        matchedColSet !== undefined
            ? new Set(
                  matchedColSet.columns.filter((k) => !UNSAFE_OBJECT_KEYS.has(k) && colByKey.has(k)),
              )
            : activeVisibleColumns.length > 0
              ? new Set(activeVisibleColumns)
              : null

    if (baseVisibleSet !== null) {
        for (const col of schema.columns) {
            if (UNSAFE_OBJECT_KEYS.has(col.key)) {
                continue
            }
            nextVisibility[col.key] =
                baseVisibleSet.has(col.key) || (!col.toggleable && !col.hidden_by_default)
        }
    }

    const nextOrder: ColumnOrderState | undefined =
        matchedColSet !== undefined
            ? mergeColumnOrder(
                  matchedColSet.columns,
                  schema.columns.map((c) => c.key),
              )
            : undefined

    for (const key of activeShow) {
        nextVisibility[key] = true
    }
    for (const key of activeHide) {
        nextVisibility[key] = false
    }

    for (const col of schema.columns) {
        if (!UNSAFE_OBJECT_KEYS.has(col.key) && !col.toggleable && !col.hidden_by_default) {
            nextVisibility[col.key] = true
        }
    }

    const visibleCount = schema.columns.filter(
        (c) => (nextVisibility[c.key] ?? !c.hidden_by_default) !== false,
    ).length
    if (visibleCount === 0) {
        return null
    }

    return {
        columnVisibility: nextVisibility,
        ...(nextOrder !== undefined ? { columnOrder: nextOrder } : {}),
    }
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
    const previousUiSnapshot = shallowRef<AiUiSnapshot | null>(null)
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

    const canColumnVisibility = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.column_visibility &&
                s.capabilities.ai_column_visibility &&
                s.capabilities.column_visibility,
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

        let uiStatePayload: AiQueryRequestPayload['ui_state']
        if (canColumnVisibility.value && options.getUiSnapshot) {
            const currentUi = options.getUiSnapshot()
            const columnVisibilityPayload: Record<string, boolean> = {}
            for (const col of options.schema.value.columns) {
                if (UNSAFE_OBJECT_KEYS.has(col.key)) {
                    continue
                }
                const rawVal = currentUi.columnVisibility[col.key]
                columnVisibilityPayload[col.key] =
                    rawVal !== undefined ? Boolean(rawVal) : !col.hidden_by_default
            }
            uiStatePayload = { column_visibility: columnVisibilityPayload }
        }

        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
            merge_mode: mergeMode,
            ...(uiStatePayload !== undefined ? { ui_state: uiStatePayload } : {}),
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

        const hasEffectiveQueryPatch = hasEffectiveQueryField(
            currentProposal.patch,
            excludedChipKeys.value,
        )
        const currentUiSnapshot =
            canColumnVisibility.value && options.getUiSnapshot ? options.getUiSnapshot() : null
        const nextUiSnapshot =
            currentUiSnapshot !== null && options.applyUiSnapshot
                ? buildAppliedUiSnapshot(
                      currentProposal.ui_patch,
                      currentUiSnapshot,
                      options.schema.value,
                      excludedChipKeys.value,
                  )
                : null

        if (!hasEffectiveQueryPatch && nextUiSnapshot === null) {
            return
        }

        const currentState = options.queryState.value
        let appliedQueryPatch: Partial<TableQueryState> | null = null
        let nextStateSnapshot: TableQueryState | null = null

        if (hasEffectiveQueryPatch) {
            nextStateSnapshot = cloneQueryState(currentState)
            const mergeMode =
                lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
            const defaultTab = options.schema.value.tabs[0]?.key ?? null

            appliedQueryPatch = buildAppliedPatch(
                currentProposal.patch,
                nextStateSnapshot,
                excludedChipKeys.value,
                mergeMode,
                options.schema.value.default_sort,
                defaultTab,
            )
        }

        previousStateSnapshot.value = nextStateSnapshot
        previousUiSnapshot.value =
            nextUiSnapshot !== null && currentUiSnapshot !== null
                ? {
                      columnVisibility: { ...currentUiSnapshot.columnVisibility },
                      ...(nextUiSnapshot.columnOrder !== undefined &&
                      currentUiSnapshot.columnOrder !== undefined
                          ? { columnOrder: [...currentUiSnapshot.columnOrder] }
                          : {}),
                  }
                : null
        lastAppliedExplanation.value = currentProposal.explanation
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        if (nextUiSnapshot !== null) {
            options.applyUiSnapshot?.(nextUiSnapshot)
        }
        if (appliedQueryPatch !== null) {
            options.applyQueryState(appliedQueryPatch)
        }
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value =
            previousStateSnapshot.value !== null || previousUiSnapshot.value !== null
                ? 'applied'
                : 'idle'
    }

    function undoLastAiQuery(): void {
        const stateSnapshot = previousStateSnapshot.value
        const uiSnapshot = previousUiSnapshot.value
        if (!stateSnapshot && !uiSnapshot) {
            return
        }

        let restoredQuery: TableQueryState | null = null
        if (stateSnapshot) {
            const currentState = options.queryState.value
            restoredQuery = cloneQueryState(stateSnapshot)
            if (currentState.date_start !== undefined && stateSnapshot.date_start === undefined) {
                restoredQuery.date_start = undefined
            }
            if (currentState.date_end !== undefined && stateSnapshot.date_end === undefined) {
                restoredQuery.date_end = undefined
            }
            if (currentState.date_period !== undefined && stateSnapshot.date_period === undefined) {
                restoredQuery.date_period = undefined
            }
        }

        const restoredUi: AiUiSnapshot | null = uiSnapshot
            ? {
                  columnVisibility: { ...uiSnapshot.columnVisibility },
                  ...(uiSnapshot.columnOrder !== undefined
                      ? { columnOrder: [...uiSnapshot.columnOrder] }
                      : {}),
              }
            : null

        previousStateSnapshot.value = null
        previousUiSnapshot.value = null
        lastAppliedExplanation.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'idle'

        if (restoredUi) {
            options.applyUiSnapshot?.(restoredUi)
        }
        if (restoredQuery) {
            options.applyQueryState(restoredQuery)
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
                    : previousStateSnapshot.value !== null || previousUiSnapshot.value !== null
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
        canColumnVisibility,
        canSummarize,
        canImportAssist,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        previousUiSnapshot: previousUiSnapshot as Readonly<Ref<AiUiSnapshot | null>>,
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
        cancelAiRequests,
    }
}

export { buildProposalChipKey }

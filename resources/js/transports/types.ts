import { computed, type ComputedRef, type Ref } from 'vue'
import {
    appendSerializedQueryEntry,
    normalizeCurrencyParam,
    normalizeGroupByLevels,
    sanitizeViewOptions,
    shouldPreserveEmptyViewOptionArray,
} from '../utils/queryState'
import { sanitizeSafeUrl } from '../utils/url'
import type { ActionToastTone } from '../types/components'
import type { PaginationMode } from '../types/schema'
import type { NonPaginatedTableQueryState, TableQueryState } from '../types/state'
import type {
    ActionExecutionPayload,
    ActionExecutionResponse,
    AttachmentDeleteResponse,
    AttachmentListResponse,
    AttachmentUploadResponse,
    BulkActionDryRunPayload,
    BulkActionDryRunResponse,
    AiActionItemsRequestPayload,
    AiActionItemsResponse,
    AiActionProposalResponse,
    AiActionProposeRequestPayload,
    AiTokenBudgetScope,
    BulkActionStatusResponse,
    ExportInitResponse,
    ExportRequestPayload,
    ExportStatusResponse,
    FilterOptionsResponse,
    ImportCommitPayload,
    ImportCommitResponse,
    ImportPreviewResponse,
    ImportRepreviewPayload,
    ImportStatusResponse,
    IncludeSection,
    MergeRecordsPreviewPayload,
    MergeRecordsPreviewResponse,
    PaginationMeta,
    PivotPayload,
    RowDetailPayload,
    SetOperationPayload,
    TableChartSeries,
    TableDebugTelemetry,
    TableDynamicPayload,
    TableEndpoints,
    TabulaErrorPayload,
    TableGroupItem,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
    TableSummaries,
    UndoTokenPayload,
} from '../types/wire'
import type {
    AttachmentUploadOptions,
    KeydownDelegateOptions,
    TableHttpClient,
    TableTransport,
    TransportConnection,
    TransportContext,
    WriteRequestOptions,
} from '../types/transport'

export type {
    AttachmentUploadOptions,
    FetchTransportOptions,
    InertiaTransportOptions,
    KeydownDelegateOptions,
    TableHttpClient,
    TableHttpMethod,
    TableHttpRequest,
    TableHttpResponse,
    TableTransport,
    TanStackQueryTransportOptions,
    TransportConnection,
    TransportContext,
    WriteRequestOptions,
} from '../types/transport'

function readNonEmptyString(value: unknown): string | null {
    return typeof value === 'string' && value.trim() !== '' ? value : null
}

function resolveErrorField(explicit: string | null | undefined, fallback: unknown): string | null {
    return readNonEmptyString(explicit !== undefined ? explicit : fallback)
}

const AI_TOKEN_BUDGET_SCOPES: ReadonlySet<string> = new Set<AiTokenBudgetScope>([
    'user_daily',
    'user_monthly',
    'tenant_daily',
    'tenant_monthly',
])

export function parseAiTokenBudgetScope(value: unknown): AiTokenBudgetScope | null {
    return typeof value === 'string' && AI_TOKEN_BUDGET_SCOPES.has(value)
        ? (value as AiTokenBudgetScope)
        : null
}

export function parsePositiveFiniteNumber(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) && value > 0 ? value : null
}

function asErrorPayload(data: unknown): TabulaErrorPayload | null {
    if (data !== null && typeof data === 'object' && !Array.isArray(data)) {
        return data as TabulaErrorPayload
    }
    return null
}

export class TableHttpError extends Error {
    override readonly name = 'TableHttpError'
    readonly status: number
    readonly code: string | null
    readonly errors: Record<string, string[]>
    readonly data: unknown
    readonly provider: string | null
    readonly model: string | null
    readonly reason: string | null
    readonly detail: string | null
    readonly retryAfter: number | null
    readonly resetAt: string | null
    readonly budgetScope: AiTokenBudgetScope | null

    constructor(options: {
        message: string
        status: number
        code?: string | null | undefined
        errors?: Record<string, string[]> | undefined
        data?: unknown
        provider?: string | null | undefined
        model?: string | null | undefined
        reason?: string | null | undefined
        detail?: string | null | undefined
        retryAfter?: number | null | undefined
        resetAt?: string | null | undefined
        budgetScope?: AiTokenBudgetScope | null | undefined
    }) {
        super(options.message)
        this.status = options.status
        this.code = options.code ?? null
        this.errors = options.errors ?? {}
        this.data = options.data ?? null

        const payload = asErrorPayload(this.data)
        this.provider = resolveErrorField(options.provider, payload?.provider)
        this.model = resolveErrorField(options.model, payload?.model)
        this.reason = resolveErrorField(options.reason, payload?.reason)
        this.detail = resolveErrorField(options.detail, payload?.detail)
        this.retryAfter = parsePositiveFiniteNumber(
            options.retryAfter !== undefined ? options.retryAfter : payload?.retry_after,
        )
        this.resetAt = resolveErrorField(options.resetAt, payload?.reset_at)
        this.budgetScope = parseAiTokenBudgetScope(
            options.budgetScope !== undefined ? options.budgetScope : payload?.scope,
        )
    }

    get isContractMismatch(): boolean {
        return this.status === 409 && this.code === 'contract_mismatch'
    }

    get isVersionConflict(): boolean {
        return this.status === 409 && this.code === 'version_conflict'
    }

    get isPreviewExpired(): boolean {
        return this.status === 409 && this.code === 'preview_expired'
    }

    get isPreviewStale(): boolean {
        return this.status === 409 && this.code === 'preview_stale'
    }

    get isSelectionDrift(): boolean {
        return (
            this.status === 409 &&
            (this.code === 'selection_drift' ||
                this.code === 'preview_expired' ||
                this.code === 'preview_stale')
        )
    }

    get isApprovalStateConflict(): boolean {
        return this.status === 409 && this.code === 'approval_state_conflict'
    }

    get isAiActionExpired(): boolean {
        return this.status === 409 && this.code === 'ai_action_expired'
    }

    get isRowLocked(): boolean {
        return (
            ((this.status === 409 || this.status === 423) && this.code === 'row_locked') ||
            (this.status === 423 && this.code === 'attachment_row_locked')
        )
    }

    get isAttachmentQuarantined(): boolean {
        return (
            (this.status === 422 || this.status === 423) &&
            this.code === 'attachment_quarantined'
        )
    }

    get isAttachmentScanPending(): boolean {
        return this.status === 423 && this.code === 'attachment_scan_pending'
    }

    get isAttachmentScanFailed(): boolean {
        return (
            (this.status === 422 || this.status === 423) &&
            this.code === 'attachment_scan_failed'
        )
    }

    get isTokenBudgetExceeded(): boolean {
        return this.status === 429 && this.code === 'ai_token_budget_exceeded'
    }

    get payload(): TabulaErrorPayload | null {
        return asErrorPayload(this.data)
    }
}

export function generateIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID()
    }

    return `tabula_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 12)}`
}

function canonicalizeJsonValue(value: unknown): unknown {
    if (Array.isArray(value)) {
        return value.map(canonicalizeJsonValue)
    }

    if (value !== null && typeof value === 'object') {
        const sortedEntries = Object.entries(value).sort(([a], [b]) =>
            a < b ? -1 : a > b ? 1 : 0,
        )
        const canonical: Record<string, unknown> = Object.create(null)
        for (const [key, entryValue] of sortedEntries) {
            if (entryValue !== undefined) {
                canonical[key] = canonicalizeJsonValue(entryValue)
            }
        }
        return canonical
    }

    return value
}

export function serializeQueryStateKey(
    state: TableQueryState | NonPaginatedTableQueryState,
): string {
    const normalized: Record<string, unknown> = { ...state }
    if (
        normalized['date_start'] === null ||
        normalized['date_start'] === undefined ||
        normalized['date_start'] === ''
    ) {
        delete normalized['date_start']
    }
    if (
        normalized['date_end'] === null ||
        normalized['date_end'] === undefined ||
        normalized['date_end'] === ''
    ) {
        delete normalized['date_end']
    }
    if (
        normalized['date_period'] === null ||
        normalized['date_period'] === undefined ||
        normalized['date_period'] === ''
    ) {
        delete normalized['date_period']
    }
    if (
        normalized['compare'] === null ||
        normalized['compare'] === undefined ||
        normalized['compare'] === ''
    ) {
        delete normalized['compare']
    }
    if (
        normalized['compare_start'] === null ||
        normalized['compare_start'] === undefined ||
        normalized['compare_start'] === ''
    ) {
        delete normalized['compare_start']
    }
    if (
        normalized['compare_end'] === null ||
        normalized['compare_end'] === undefined ||
        normalized['compare_end'] === ''
    ) {
        delete normalized['compare_end']
    }
    const normalizedGroupLevels =
        typeof normalized['group_by'] === 'string' && normalized['group_by'] !== ''
            ? normalizeGroupByLevels(normalized['group_by'])
            : normalizeGroupByLevels(normalized['group_by_levels'])
    if (normalizedGroupLevels.length > 1) {
        normalized['group_by'] = normalizedGroupLevels.join(',')
        normalized['group_by_levels'] = normalizedGroupLevels
    } else {
        delete normalized['group_by_levels']
        if (normalizedGroupLevels.length === 1 && normalizedGroupLevels[0] !== undefined) {
            normalized['group_by'] = normalizedGroupLevels[0]
        }
    }
    const normalizedCurrency = normalizeCurrencyParam(normalized['currency'])
    if (normalizedCurrency === undefined) {
        delete normalized['currency']
    } else {
        normalized['currency'] = normalizedCurrency
    }
    const sanitizedViewOptions = sanitizeViewOptions(state.view_options)
    if (sanitizedViewOptions === undefined) {
        delete normalized['view_options']
    } else {
        normalized['view_options'] = sanitizedViewOptions
    }
    return JSON.stringify(canonicalizeJsonValue(normalized))
}

export interface BuildQueryParamsOptions {
    paginationMode?: PaginationMode | undefined
    rangeOffset?: number | undefined
    rangeLimit?: number | undefined
}

function appendCommonQueryParams(params: URLSearchParams, state: TableQueryState): void {
    if (state.search !== '') {
        params.set('search', state.search)
    }

    state.sort.forEach((clause, index) => {
        params.set(`sort[${index}][column]`, clause.column)
        params.set(`sort[${index}][direction]`, clause.direction)
    })

    for (const [filterKey, filterVal] of Object.entries(state.filters)) {
        appendSerializedQueryEntry(params, `filters[${filterKey}]`, filterVal)
    }

    if (state.tab !== null && state.tab !== '') {
        params.set('tab', state.tab)
    }

    for (const preset of state.filter_presets) {
        if (preset !== '') {
            params.append('filter_presets[]', preset)
        }
    }

    if (state.timezone !== '') {
        params.set('timezone', state.timezone)
    }
}

export function buildFlatQueryParams(
    state: TableQueryState,
    include?: readonly IncludeSection[] | undefined,
    options?: BuildQueryParamsOptions | undefined,
): URLSearchParams {
    const params = new URLSearchParams()

    if (options?.paginationMode !== 'none') {
        if (state.cursor !== null && state.cursor !== '') {
            params.set('cursor', state.cursor)
        } else {
            params.set('page', String(state.page))
        }

        params.set('per_page', String(state.per_page))
    }

    appendCommonQueryParams(params, state)

    const normalizedGroupLevels =
        state.group_by !== null && state.group_by !== ''
            ? normalizeGroupByLevels(state.group_by)
            : normalizeGroupByLevels(state.group_by_levels)
    if (normalizedGroupLevels.length > 0) {
        params.set('group_by', normalizedGroupLevels.join(','))
    }

    if (state.view !== null && state.view !== '') {
        params.set('view', state.view)
    }

    if (state.mode !== '') {
        params.set('mode', state.mode)
    }

    if (state.now !== '') {
        params.set('now', state.now)
    }

    if (state.date_start !== undefined && state.date_start !== null && state.date_start !== '') {
        params.set('date_start', state.date_start)
    }

    if (state.date_end !== undefined && state.date_end !== null && state.date_end !== '') {
        params.set('date_end', state.date_end)
    }

    if (state.date_period !== undefined && state.date_period !== null) {
        params.set('date_period', state.date_period)
    }

    if (state.compare !== undefined && state.compare !== null) {
        params.set('compare', state.compare)
        if (state.compare === 'custom') {
            if (
                state.compare_start !== undefined &&
                state.compare_start !== null &&
                state.compare_start !== ''
            ) {
                params.set('compare_start', state.compare_start)
            }
            if (
                state.compare_end !== undefined &&
                state.compare_end !== null &&
                state.compare_end !== ''
            ) {
                params.set('compare_end', state.compare_end)
            }
        }
    }

    const normalizedCurrency = normalizeCurrencyParam(state.currency)
    if (normalizedCurrency !== undefined) {
        params.set('currency', normalizedCurrency)
    }

    const sanitizedViewOptions = sanitizeViewOptions(state.view_options)
    if (sanitizedViewOptions !== undefined) {
        for (const [optKey, optVal] of Object.entries(sanitizedViewOptions)) {
            appendSerializedQueryEntry(params, `view_options[${optKey}]`, optVal, {
                preserveEmptyArray: shouldPreserveEmptyViewOptionArray(optKey),
            })
        }
    }

    if (options?.rangeOffset !== undefined && Number.isFinite(options.rangeOffset) && options.rangeOffset >= 0) {
        params.set('range_offset', String(Math.floor(options.rangeOffset)))
    }

    if (options?.rangeLimit !== undefined && Number.isFinite(options.rangeLimit) && options.rangeLimit > 0) {
        params.set('range_limit', String(Math.floor(options.rangeLimit)))
    }

    if (include !== undefined) {
        if (include.length === 0) {
            params.set('include_schema', '0')
            params.set('include_charts', '0')
        } else {
            for (const section of include) {
                params.append('include[]', section)
            }
        }
    }

    return params
}

export function buildTableGetUrl(
    baseUrl: string,
    state: TableQueryState,
    include?: readonly IncludeSection[] | undefined,
    options?: BuildQueryParamsOptions | undefined,
): string {
    const query = buildFlatQueryParams(state, include, options).toString()
    if (query === '') {
        return baseUrl
    }

    const separator = baseUrl.includes('?') ? '&' : '?'
    return `${baseUrl}${separator}${query}`
}

export function buildActionModalUrl(
    template: string,
    actionKey: string,
    rowKey?: string,
): string {
    const base = template.replace(/\{action\}|%7Baction%7D/gi, encodeURIComponent(actionKey))
    if (rowKey === undefined || rowKey === '') {
        return base
    }
    const separator = base.includes('?') ? '&' : '?'
    return `${base}${separator}row_key=${encodeURIComponent(rowKey)}`
}

export function buildFilterOptionsUrl(template: string, filterKey: string): string {
    return template.replace(/\{filter\}|%7Bfilter%7D/gi, encodeURIComponent(filterKey))
}

export function buildRowDetailsUrl(template: string, rowKey: string): string {
    return template.replace(
        /\{rowKey\}|\{row_key\}|%7BrowKey%7D|%7Brow_key%7D|__ROW_KEY__/gi,
        encodeURIComponent(rowKey),
    )
}

export function buildRowHistoryUrl(
    template: string,
    rowKey: string,
    query?: Record<string, string | number | null | undefined> | undefined,
): string {
    const base = buildRowDetailsUrl(template, rowKey)
    if (!query) {
        return base
    }
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(query)) {
        if (value !== undefined && value !== null && value !== '') {
            params.set(key, String(value))
        }
    }
    const qs = params.toString()
    if (qs === '') {
        return base
    }
    const separator = base.includes('?') ? '&' : '?'
    return `${base}${separator}${qs}`
}

export function buildAttachmentsUrl(
    template: string,
    rowKey: string,
    columnKey: string,
): string {
    return template
        .replace(
            /\{rowKey\}|\{row_key\}|%7BrowKey%7D|%7Brow_key%7D|__ROW_KEY__/gi,
            encodeURIComponent(rowKey),
        )
        .replace(
            /\{column\}|\{columnKey\}|\{column_key\}|%7Bcolumn%7D|%7BcolumnKey%7D|%7Bcolumn_key%7D|__COLUMN__/gi,
            encodeURIComponent(columnKey),
        )
}

export function buildAttachmentDeleteUrl(
    template: string,
    rowKey: string,
    columnKey: string,
    attachmentId: string,
): string {
    return buildAttachmentsUrl(template, rowKey, columnKey).replace(
        /\{attachmentId\}|\{attachment_id\}|%7BattachmentId%7D|%7Battachment_id%7D|__ATTACHMENT_ID__/gi,
        encodeURIComponent(attachmentId),
    )
}

export interface BuildTreeChildrenUrlOptions {
    page?: number | undefined
    perPage?: number | undefined
    unfiltered?: boolean | undefined
}

export function buildTreeChildrenUrl(
    template: string,
    rowKey: string,
    queryState: TableQueryState,
    options?: BuildTreeChildrenUrlOptions | undefined,
): string {
    const base = buildRowDetailsUrl(template, rowKey)
    const params = new URLSearchParams()

    if (options?.page !== undefined && Number.isFinite(options.page) && options.page >= 1) {
        params.set('page', String(Math.floor(options.page)))
    }
    if (
        options?.perPage !== undefined &&
        Number.isFinite(options.perPage) &&
        options.perPage >= 1
    ) {
        params.set('per_page', String(Math.floor(options.perPage)))
    }
    if (options?.unfiltered === true) {
        params.set('unfiltered', '1')
    }

    appendCommonQueryParams(params, queryState)

    const query = params.toString()
    if (query === '') {
        return base
    }
    const separator = base.includes('?') ? '&' : '?'
    return `${base}${separator}${query}`
}

export interface ExternalRowSource<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    findRow?: ((rowKey: string) => TableRow<TCells> | undefined) | undefined
    patchRows?: ((rows: readonly TableRow<TCells>[]) => void) | undefined
}

export interface ServerTableRuntimeBridge<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    readonly endpoints: ComputedRef<TableEndpoints>
    readonly httpClient: TableHttpClient
    readonly transport: TableTransport<TableRow<TCells>>
    readonly patchRows: (rows: readonly TableRow<TCells>[]) => void
    readonly refresh: (options?: { forceWriteConnection?: boolean }) => Promise<void>
    readonly registerUndoToast: (undo: UndoTokenPayload) => void
    readonly pushActionToast: (
        message: string,
        tone?: ActionToastTone,
        durationMs?: number,
    ) => string
    readonly setRowsSelection: (rows: readonly TableRow<TCells>[], checked: boolean) => void
    readonly registerExternalRowSource: (source: ExternalRowSource<TCells>) => () => void
    readonly registerKeydownDelegate: (
        delegate: (event: KeyboardEvent) => boolean | void,
        options?: KeydownDelegateOptions,
    ) => () => void
}

const serverTableRuntimeBridgeRegistry = new WeakMap<
    object,
    ServerTableRuntimeBridge<Record<string, unknown>>
>()

export function registerServerTableRuntimeBridge<TCells extends Record<string, unknown>>(
    controller: object,
    bridge: ServerTableRuntimeBridge<TCells>,
): void {
    serverTableRuntimeBridgeRegistry.set(
        controller,
        bridge as unknown as ServerTableRuntimeBridge<Record<string, unknown>>,
    )
}

export function getServerTableRuntimeBridge<TCells extends Record<string, unknown>>(
    controller: object,
): ServerTableRuntimeBridge<TCells> | undefined {
    return serverTableRuntimeBridgeRegistry.get(controller) as
        | ServerTableRuntimeBridge<TCells>
        | undefined
}

export function triggerBlobDownload(blob: Blob, filename: string): void {
    if (
        typeof document === 'undefined' ||
        typeof URL === 'undefined' ||
        typeof URL.createObjectURL !== 'function'
    ) {
        return
    }
    const objectUrl = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = objectUrl
    link.download = filename
    link.style.display = 'none'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    setTimeout(() => URL.revokeObjectURL(objectUrl), 1000)
}

export function triggerUrlDownload(url: string): void {
    const safeUrl = sanitizeSafeUrl(url)
    if (!safeUrl || typeof document === 'undefined') {
        return
    }
    const link = document.createElement('a')
    link.href = safeUrl
    link.download = ''
    link.style.display = 'none'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
}

export interface PayloadBindings<TBoundRow extends TableRow = TableRow> {
    rows: ComputedRef<readonly TBoundRow[]>
    dynamic: ComputedRef<TableDynamicPayload>
    meta: ComputedRef<PaginationMeta>
    summaries: ComputedRef<TableSummaries>
    groups: ComputedRef<readonly TableGroupItem[]>
    charts: ComputedRef<Record<string, TableChartSeries>>
    pivot: ComputedRef<PivotPayload | null>
    debug: ComputedRef<TableDebugTelemetry | null>
    serverState: ComputedRef<TableQueryState>
}

export function createPayloadBindings<TBoundRow extends TableRow = TableRow>(
    payloadRef:
        | Ref<TableInitialPayload<TBoundRow['cells'], TBoundRow>>
        | ComputedRef<TableInitialPayload<TBoundRow['cells'], TBoundRow>>,
): PayloadBindings<TBoundRow> {
    return {
        rows: computed(() => payloadRef.value.data),
        dynamic: computed(() => payloadRef.value.dynamic),
        meta: computed(() => payloadRef.value.meta),
        summaries: computed(() => payloadRef.value.summaries),
        groups: computed(() => payloadRef.value.groups),
        charts: computed(() => payloadRef.value.charts),
        pivot: computed(() => payloadRef.value.pivot ?? null),
        debug: computed(() => payloadRef.value.debug),
        serverState: computed(() => payloadRef.value.state),
    }
}

export function patchRowsInPayload<
    TBoundRow extends TableRow = TableRow,
    TPayload extends
        | TableInitialPayload<TBoundRow['cells'], TBoundRow>
        | TableRefreshPayload<TBoundRow['cells'], TBoundRow> = TableInitialPayload<
        TBoundRow['cells'],
        TBoundRow
    >,
>(payload: TPayload, nextRows: readonly NoInfer<TBoundRow>[]): TPayload {
    if (nextRows.length === 0) {
        return payload
    }

    const updatesByKey = new Map<string, TBoundRow>()
    for (const row of nextRows) {
        updatesByKey.set(row._key, row)
    }

    let changed = false
    const nextData = payload.data.map((row) => {
        const replacement = updatesByKey.get(row._key)
        if (replacement !== undefined) {
            changed = true
            return replacement
        }
        return row
    })

    if (!changed) {
        return payload
    }

    return {
        ...payload,
        data: nextData,
    }
}

export function insertRowIntoPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
>(
    payload: TableInitialPayload<TCells, TRow>,
    row: TRow,
    position: 'top' | 'bottom' = 'top',
): TableInitialPayload<TCells, TRow> {
    const alreadyPresent = payload.data.some((entry) => entry._key === row._key)
    const nextData = alreadyPresent
        ? payload.data.map((entry) => (entry._key === row._key ? row : entry))
        : position === 'bottom'
          ? [...payload.data, row]
          : [row, ...payload.data]
    const nextMeta =
        !alreadyPresent && payload.meta.mode === 'offset'
            ? {
                  ...payload.meta,
                  total: payload.meta.total + 1,
              }
            : !alreadyPresent && payload.meta.mode === 'none'
              ? payload.meta.virtual !== undefined && payload.meta.virtual !== null
                  ? {
                        ...payload.meta,
                        total: payload.meta.total + 1,
                        from: payload.meta.from ?? 1,
                        to:
                            payload.meta.to !== null
                                ? Math.min(payload.meta.total + 1, payload.meta.to + 1)
                                : 1,
                        has_more: payload.meta.total + 1 > nextData.length,
                        virtual: {
                            ...payload.meta.virtual,
                            total: payload.meta.virtual.total + 1,
                        },
                    }
                  : payload.schema?.virtualization?.enabled === true
                    ? {
                          ...payload.meta,
                          total: payload.meta.total + 1,
                          from: payload.meta.from ?? 1,
                          to:
                              payload.meta.to !== null
                                  ? Math.min(payload.meta.total + 1, payload.meta.to + 1)
                                  : 1,
                          has_more: payload.meta.total + 1 > nextData.length,
                      }
                    : {
                          ...payload.meta,
                          total: payload.meta.total + 1,
                          per_page: payload.meta.total + 1,
                          from: 1,
                          to: payload.meta.total + 1,
                      }
              : payload.meta

    return {
        ...payload,
        data: nextData,
        meta: nextMeta,
    }
}

export function createConnectionFetchRange<TBoundRow extends TableRow = TableRow>(
    context: TransportContext<TBoundRow>,
): NonNullable<TransportConnection<TBoundRow>['fetchRange']> {
    return async function fetchRange(range, rangeOptions) {
        const url = buildTableGetUrl(
            context.endpoints.value.get,
            context.queryState.value,
            rangeOptions?.include ?? ['rows'],
            {
                paginationMode: context.schema.value.pagination_mode,
                rangeOffset: range.offset,
                rangeLimit: range.limit,
            },
        )
        const response = await context.httpClient.request<
            TableRefreshPayload<TBoundRow['cells'], TBoundRow>
        >({
            url,
            method: 'GET',
            headers: {
                'If-None-Match-Schema': context.schemaHash.value,
            },
            ...(rangeOptions?.signal !== undefined ? { signal: rangeOptions.signal } : {}),
        })
        return response.data
    }
}

export function createBaseTransportWriteMethods(
    httpClient: TableHttpClient,
): Omit<TableTransport, 'mode' | 'connect' | 'refresh' | 'prefetchPage'> & {
    previewAction: NonNullable<TableTransport['previewAction']>
    listAttachments: NonNullable<TableTransport['listAttachments']>
    uploadAttachment: NonNullable<TableTransport['uploadAttachment']>
    deleteAttachment: NonNullable<TableTransport['deleteAttachment']>
} {
    function previewAction(
        endpoint: string,
        payload: BulkActionDryRunPayload,
        options?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<BulkActionDryRunResponse>
    function previewAction(
        endpoint: string,
        payload: MergeRecordsPreviewPayload,
        options?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<MergeRecordsPreviewResponse>
    async function previewAction(
        endpoint: string,
        payload: BulkActionDryRunPayload | MergeRecordsPreviewPayload,
        options?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<BulkActionDryRunResponse | MergeRecordsPreviewResponse> {
        const response = await httpClient.request<
            BulkActionDryRunResponse | MergeRecordsPreviewResponse
        >({
            url: endpoint,
            method: 'POST',
            body: payload,
            ...(options?.precognition !== undefined
                ? { precognition: options.precognition }
                : {}),
            ...(options?.signal !== undefined ? { signal: options.signal } : {}),
        })
        return response.data
    }

    return {
        async mutateSet<TResponse = unknown>(
            endpoint: string,
            payload: SetOperationPayload,
            options?: WriteRequestOptions,
        ): Promise<TResponse> {
            const response = await httpClient.request<TResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.precognition !== undefined
                    ? { precognition: options.precognition }
                    : {}),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async executeAction(
            endpoint: string,
            payload: ActionExecutionPayload,
            options?: WriteRequestOptions,
        ): Promise<ActionExecutionResponse> {
            const response = await httpClient.request<ActionExecutionResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                responseType: 'auto',
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.precognition !== undefined
                    ? { precognition: options.precognition }
                    : {}),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        previewAction,

        async fetchActionModalProps<TProps = Record<string, unknown>>(
            endpoint: string,
        ): Promise<TProps> {
            const response = await httpClient.request<TProps>({
                url: endpoint,
                method: 'GET',
            })
            return response.data
        },

        async pollActionStatus(statusUrl: string): Promise<BulkActionStatusResponse> {
            const response = await httpClient.request<BulkActionStatusResponse>({
                url: statusUrl,
                method: 'GET',
            })
            return response.data
        },

        async requestExport(
            endpoint: string,
            payload: ExportRequestPayload,
            options?: WriteRequestOptions,
        ): Promise<ExportInitResponse> {
            const response = await httpClient.request<ExportInitResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                responseType: 'auto',
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async pollExportStatus(statusUrl: string): Promise<ExportStatusResponse> {
            const response = await httpClient.request<ExportStatusResponse>({
                url: statusUrl,
                method: 'GET',
            })
            return response.data
        },

        async fetchFilterOptions(
            endpoint: string,
            params: {
                q?: string | undefined
                page?: number | undefined
                depends?: Record<string, unknown> | undefined
            },
            signal?: AbortSignal,
        ): Promise<FilterOptionsResponse> {
            const searchParams = new URLSearchParams()
            if (params.q !== undefined && params.q !== '') {
                searchParams.set('q', params.q)
            }
            if (params.page !== undefined) {
                searchParams.set('page', String(params.page))
            }
            if (params.depends) {
                for (const [key, value] of Object.entries(params.depends)) {
                    appendSerializedQueryEntry(searchParams, `depends[${key}]`, value)
                }
            }

            const query = searchParams.toString()
            const url = query === '' ? endpoint : `${endpoint}${endpoint.includes('?') ? '&' : '?'}${query}`

            const response = await httpClient.request<FilterOptionsResponse>({
                url,
                method: 'GET',
                ...(signal !== undefined ? { signal } : {}),
            })
            return response.data
        },

        async fetchRowDetails(endpoint: string, signal?: AbortSignal): Promise<RowDetailPayload> {
            const response = await httpClient.request<RowDetailPayload>({
                url: endpoint,
                method: 'GET',
                ...(signal !== undefined ? { signal } : {}),
            })
            return response.data
        },

        async importPreview(
            endpoint: string,
            payload: FormData | ImportRepreviewPayload,
            options?: WriteRequestOptions,
        ): Promise<ImportPreviewResponse> {
            const response = await httpClient.request<ImportPreviewResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                ...(options?.precognition !== undefined
                    ? { precognition: options.precognition }
                    : {}),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async importCommit(
            endpoint: string,
            payload: ImportCommitPayload,
            options?: WriteRequestOptions,
        ): Promise<ImportCommitResponse> {
            const response = await httpClient.request<ImportCommitResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async pollImportStatus(statusUrl: string): Promise<ImportStatusResponse> {
            const response = await httpClient.request<ImportStatusResponse>({
                url: statusUrl,
                method: 'GET',
            })
            return response.data
        },

        async aiProposeAction(
            endpoint: string,
            payload: AiActionProposeRequestPayload,
            options?: Pick<WriteRequestOptions, 'signal'>,
        ): Promise<AiActionProposalResponse> {
            const response = await httpClient.request<AiActionProposalResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async aiActionItems(
            endpoint: string,
            payload: AiActionItemsRequestPayload,
            options?: Pick<WriteRequestOptions, 'signal'>,
        ): Promise<AiActionItemsResponse> {
            const response = await httpClient.request<AiActionItemsResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },

        async listAttachments(
            endpoint: string,
            signal?: AbortSignal,
        ): Promise<AttachmentListResponse> {
            const response = await httpClient.request<AttachmentListResponse>({
                url: endpoint,
                method: 'GET',
                ...(signal !== undefined ? { signal } : {}),
            })
            return response.data
        },

        async uploadAttachment(
            endpoint: string,
            formData: FormData,
            options?: AttachmentUploadOptions,
        ): Promise<AttachmentUploadResponse> {
            options?.onProgress?.(0)
            const response = await httpClient.request<AttachmentUploadResponse>({
                url: endpoint,
                method: 'POST',
                body: formData,
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.precognition !== undefined
                    ? { precognition: options.precognition }
                    : {}),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            options?.onProgress?.(100)
            return response.data
        },

        async deleteAttachment(
            endpoint: string,
            options?: WriteRequestOptions,
        ): Promise<AttachmentDeleteResponse> {
            const response = await httpClient.request<AttachmentDeleteResponse>({
                url: endpoint,
                method: 'DELETE',
                idempotencyKey: options?.idempotencyKey ?? generateIdempotencyKey(),
                ...(options?.signal !== undefined ? { signal: options.signal } : {}),
            })
            return response.data
        },
    }
}

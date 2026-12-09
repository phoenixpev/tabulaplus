import type {
    ActionResultStatus,
    ActionSchema,
    DatePeriod,
    SemanticTone,
    TableDensity,
    TableSchema,
    WrapMode,
    XlsxMultiSelectMode,
} from './schema'
import type {
    FilterValue,
    NonPaginatedTableQueryState,
    SortClause,
    TableQueryState,
} from './state'

export interface DateWindowMeta {
    period: DatePeriod
    date_column: string
    start: string
    end: string
    prev_start: string
    prev_end: string
    next_start: string
    next_end: string
    label: string
}

export interface GridPaginationMeta {
    items_per_row: number
    rows_per_page: number
    rows_per_page_options: readonly number[]
    items_per_page: number
}

export interface OffsetPaginationMeta {
    mode: 'offset'
    current_page: number
    per_page: number
    total: number
    total_is_estimate: boolean
    total_capped: boolean
    last_page: number
    from: number | null
    to: number | null
    next_cursor: null
    prev_cursor: null
    has_more: boolean
    has_previous: boolean
    date_window?: DateWindowMeta | null | undefined
    grid_pagination?: GridPaginationMeta | null | undefined
}

export interface SimplePaginationMeta {
    mode: 'simple'
    current_page: number
    per_page: number
    total: null
    total_is_estimate?: false | undefined
    total_capped?: false | undefined
    last_page: null
    from: number | null
    to: number | null
    next_cursor?: null | undefined
    prev_cursor?: null | undefined
    has_more: boolean
    has_previous: boolean
    date_window?: DateWindowMeta | null | undefined
    grid_pagination?: GridPaginationMeta | null | undefined
}

export interface CursorPaginationMeta {
    mode: 'cursor' | 'load_more'
    current_page?: number | null | undefined
    per_page: number
    total: number | null
    total_is_estimate?: boolean | undefined
    total_capped?: boolean | undefined
    last_page?: null | undefined
    from?: number | null | undefined
    to?: number | null | undefined
    next_cursor: string | null
    prev_cursor: string | null
    has_more: boolean
    has_previous: boolean
    date_window?: DateWindowMeta | null | undefined
    grid_pagination?: GridPaginationMeta | null | undefined
}

export interface VirtualRangeMeta {
    offset: number
    limit: number
    total: number
}

export interface NonePaginationMeta {
    mode: 'none'
    current_page: 1
    per_page: number
    total: number
    total_is_estimate: false
    total_capped: false
    last_page: 1
    from: number | null
    to: number | null
    next_cursor: null
    prev_cursor: null
    has_more: boolean
    has_previous: boolean
    virtual?: VirtualRangeMeta | null | undefined
    date_window?: DateWindowMeta | null | undefined
    grid_pagination?: GridPaginationMeta | null | undefined
}

export type PaginationMeta =
    | OffsetPaginationMeta
    | SimplePaginationMeta
    | CursorPaginationMeta
    | NonePaginationMeta

export type TablePaginationMeta = PaginationMeta

export type TableMeta = PaginationMeta

export interface ColumnPinningPreference {
    left: string[]
    right: string[]
}

export interface ColumnPreferencesState {
    visible: string[]
    order: string[]
    pinned: ColumnPinningPreference
    widths?: Record<string, number> | undefined
    wrap_mode?: WrapMode | undefined
}

export interface SavedViewStateSchema {
    filters?: Record<string, FilterValue> | undefined
    search?: string | undefined
    sort?: SortClause[] | undefined
    per_page?: number | undefined
    tab?: string | null | undefined
    filter_presets?: string[] | undefined
    group_by?: string | null | undefined
    mode?: string | undefined
    columns?: {
        visible?: string[] | undefined
        order?: string[] | undefined
        pinned?: ColumnPinningPreference | undefined
        widths?: Record<string, number> | undefined
    } | undefined
}

export interface SavedViewSchema {
    id: string
    name: string
    group: string | null
    is_preset: boolean
    is_shared: boolean
    is_locked: boolean
    is_pinned: boolean
    is_default: boolean
    can_edit: boolean
    state: SavedViewStateSchema
}

export interface TablePrefillDraftEdit {
    row_key: string
    column: string
    interaction: string
    value: unknown
}

export interface TablePrefillPayload {
    selected_keys?: readonly string[] | undefined
    selection_cohort?: Record<string, string | number | boolean | null> | null | undefined
    quick_create?: Record<string, unknown> | undefined
    draft_edits?: readonly TablePrefillDraftEdit[] | undefined
    rows_prefilled?: boolean | undefined
}

export interface TableDynamicPayload {
    tab_counts: Record<string, number>
    views: SavedViewSchema[]
    preferences: {
        density: TableDensity
        per_page: number
        columns: ColumnPreferencesState
    }
    client_storage_scope: string
    prefill?: TablePrefillPayload | null | undefined
}

export interface TableEndpoints {
    page: string | null
    get: string
    set: string | null
    action: string | null
    action_modal: string | null
    action_status: string | null
    export: string | null
    import_template: string | null
    import_preview: string | null
    import: string | null
    filter_options: string | null
    row_details: string | null
    scoped: string | null
    ai_query?: string | null | undefined
    ai_summarize?: string | null | undefined
    ai_import_assist?: string | null | undefined
    ai_saved_views?: string | null | undefined
    ai_quick_create?: string | null | undefined
    ai_investigate?: string | null | undefined
    ai_what_if?: string | null | undefined
}

export interface RowLockInfo {
    user_id: string | number
    name: string
    expires_at: string
}

export interface RowActionMeta {
    url?: string | undefined
    payload?: Record<string, unknown> | undefined
    data?: Record<string, unknown> | undefined
    props?: Record<string, unknown> | undefined
    label?: string | undefined
    copy?: string | undefined
    filters?: Record<string, FilterValue> | undefined
}

export interface CellMetaEntry {
    tone?: SemanticTone | null | undefined
    tooltip?: string | null | undefined
}

export type CellMeta = CellMetaEntry

export interface TableRow<TCells extends Record<string, unknown> = Record<string, unknown>> {
    _key: string
    _ref?: string | null | undefined
    _version?: string | null | undefined
    _tone?: SemanticTone | null | undefined
    _url?: string | null | undefined
    _expandable?: boolean | undefined
    _pinned?: 'top' | 'bottom' | null | undefined
    _locked_by?: RowLockInfo | null | undefined
    _selectable?: boolean | undefined
    _unselectable_reason?: string | null | undefined
    _selection_cohort?: Record<string, unknown> | undefined
    _bulk_actions?: readonly string[] | undefined
    _actions?: readonly string[] | undefined
    _action_meta?: Record<string, RowActionMeta> | undefined
    _interactions?: Record<string, readonly string[]> | undefined
    _component_props?: Record<string, Record<string, unknown>> | undefined
    _cell_meta?: Record<string, CellMetaEntry> | undefined
    cells: TCells
    meta: Record<string, unknown>
}

export interface TableSummaryItem {
    key: string
    label: string
    value: number | string | Record<string, number> | null
    formatted?: string | null | undefined
    scope: 'filtered' | 'page'
}

export type TableSummaries = Record<string, TableSummaryItem[]>

export interface TableGroupItem {
    key: string
    label: string
    count: number
    subtotals?: Record<string, number | string> | undefined
    summaries?: TableSummaries | undefined
    rows?: TableRow[] | undefined
}

export interface TableChartPoint {
    label: string
    value: number
    tone?: SemanticTone | undefined
    formatted?: string | undefined
}

export interface TableChartSeries {
    key: string
    label: string
    type: 'bar' | 'line' | 'area' | 'donut'
    points?: TableChartPoint[] | undefined
    labels?: readonly string[] | undefined
    values?: readonly number[] | undefined
    tones?: readonly SemanticTone[] | undefined
    meta?: Record<string, unknown> | undefined
}

export interface TableDebugTelemetry {
    query_count?: number | undefined
    duration_ms?: number | undefined
    sql?: readonly string[] | undefined
    aggregate_timings?: Record<string, number> | undefined
    [key: string]: unknown
}

export interface TableRefreshPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
> {
    contract_version: number
    schema_hash: string
    schema: TableSchema | null
    dynamic: TableDynamicPayload
    data: TRow[]
    summaries: TableSummaries
    groups: TableGroupItem[]
    charts: Record<string, TableChartSeries>
    meta: PaginationMeta
    state: TableQueryState
    endpoints: TableEndpoints
    debug: TableDebugTelemetry | null
}

export interface TableInitialPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
> extends TableRefreshPayload<TCells, TRow> {
    schema: TableSchema
}

export type { IncludeSection } from './schema'

export interface BatchComponentInteractionItem {
    row_key: string
    column: string | null
    interaction: string
    payload: Record<string, unknown>
    version?: string | null | undefined
}

export interface BatchComponentInteractionResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    ok: boolean
    partial?: boolean | undefined
    updated_rows: TableRow<TCells>[]
    count: number
    errors?: Record<string, string[]> | undefined
    cell_errors?: Record<string, string[]> | undefined
    conflicts?: BatchVersionConflictItem<TCells>[] | undefined
}

export interface RowLockResponse {
    ok: boolean
    locked_by: RowLockInfo | null
    release_url?: string | null | undefined
    ttl_seconds?: number | undefined
    heartbeat_seconds?: number | undefined
}

export type SetOperationPayload =
    | {
          operation: 'component_interaction'
          row_key: string
          column: string | null
          interaction: string
          payload: Record<string, unknown>
          version?: string | null | undefined
      }
    | {
          operation: 'batch_component_interaction'
          changes: BatchComponentInteractionItem[]
      }
    | {
          operation: 'selection_summary'
          select_all_matching: boolean
          keys: string[]
          excluded_keys: string[]
          cohort?: Record<string, unknown> | undefined
          query?: NonPaginatedTableQueryState | undefined
      }
    | {
          operation: 'save_preferences'
          columns: ColumnPreferencesState
          density?: TableDensity | undefined
          per_page?: number | undefined
      }
    | {
          operation: 'reset_preferences'
      }
    | {
          operation: 'save_view'
          name: string
          group?: string | null | undefined
          is_shared?: boolean | undefined
          is_locked?: boolean | undefined
          is_pinned?: boolean | undefined
          visible_to_roles?: string[] | undefined
          shared_with_users?: Array<string | number> | undefined
          shared_with_teams?: Array<string | number> | undefined
          is_default?: boolean | undefined
          state: SavedViewStateSchema
      }
    | {
          operation: 'update_view'
          view_id: string
          name?: string | undefined
          group?: string | null | undefined
          is_shared?: boolean | undefined
          is_locked?: boolean | undefined
          is_pinned?: boolean | undefined
          visible_to_roles?: string[] | undefined
          shared_with_users?: Array<string | number> | undefined
          shared_with_teams?: Array<string | number> | undefined
          is_default?: boolean | undefined
          state?: SavedViewStateSchema | undefined
      }
    | {
          operation: 'delete_view'
          view_id: string
      }
    | {
          operation: 'duplicate_view'
          view_id: string
          name?: string | undefined
      }
    | {
          operation: 'acquire_lock'
          row_key: string
      }
    | {
          operation: 'heartbeat_lock'
          row_key: string
      }
    | {
          operation: 'release_lock'
          row_key: string
      }
    | {
          operation: 'persist_state'
          state: TableQueryState
      }
    | {
          operation: 'reset_state'
      }
    | {
          operation: 'reorder'
          ordered_keys: string[]
          after_key?: string | null | undefined
          before_key?: string | null | undefined
      }
    | {
          operation: 'create_snapshot'
          state: TableQueryState
      }
    | {
          operation: 'create_row'
          values: Record<string, unknown>
      }

export interface UndoTokenSchema {
    token: string
    label: string
    expires_at: string
}

export type UndoTokenPayload = UndoTokenSchema

export interface ComponentInteractionResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    ok: boolean
    status: 'success' | 'info' | 'warning'
    message?: string | null | undefined
    refresh: 'row' | 'table' | 'none'
    row?: TableRow<TCells> | null | undefined
    undo?: UndoTokenSchema | null | undefined
    meta: Record<string, unknown>
}

export interface ComponentInteractionError {
    rowKey: string
    column: string | null
    interaction: string
    status: number
    code: string | null
    message: string
    errors: Record<string, string[]>
}

export type ActionExecutionPayload =
    | {
          scope: 'table'
          action: string
          input: Record<string, unknown>
      }
    | {
          scope: 'undo'
          token: string
      }
    | {
          scope: 'row' | 'detail'
          action: string
          row_key: string
          input: Record<string, unknown>
      }
    | {
          scope: 'bulk'
          action: string
          select_all_matching: boolean
          keys: string[]
          excluded_keys: string[]
          expected_count?: number | undefined
          cohort?: Record<string, unknown> | undefined
          query?: NonPaginatedTableQueryState | undefined
          input: Record<string, unknown>
      }

export interface ActionResult {
    ok: boolean
    status: ActionResultStatus
    message: string | null
    refresh: 'table' | 'row' | 'detail' | 'none'
    clear_selection: boolean
    redirect: string | null
    download: string | null
    undo: UndoTokenSchema | null
    row: TableRow | null
    meta: Record<string, unknown>
}

export interface BulkActionQueuedResponse {
    mode: 'queued'
    batch_id: string
    status: 'pending' | 'processing'
    status_url: string
    total_rows: number
    poll_interval_ms: number
}

export interface ActionDownloadResponse {
    mode: 'download'
    filename: string | null
    blob: Blob
}

export type ActionExecutionResponse =
    | ActionResult
    | BulkActionQueuedResponse
    | ActionDownloadResponse

export type BulkActionResponse = ActionExecutionResponse

export interface BulkActionStatusResponse {
    batch_id: string
    status: 'pending' | 'processing' | 'completed' | 'failed'
    processed_rows: number
    total_rows: number
    message: string | null
    error: string | null
    result?: ActionResult | null | undefined
}

export type BulkActionBatchStatus = BulkActionStatusResponse

export interface SavePreferencesResponse {
    ok: true
    columns: ColumnPreferencesState
    density: TableDensity
    per_page: number
}

export interface SaveViewResponse {
    ok: true
    view: SavedViewSchema
}

export interface DeleteViewResponse {
    ok: true
    deleted_id: string
}

export interface CreateSnapshotResponse {
    ok: true
    snapshot_id: string
    url: string
}

export interface SelectionSummaryResponse {
    ok: true
    count: number
    summaries: TableSummaries
}

export interface CreateRowResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    ok: true
    row: TableRow<TCells>
    refresh: 'row' | 'table'
    message: string | null
}

export interface SelectionDriftConflict {
    message: string
    code: 'selection_drift'
    expected_count: number
    actual_count: number
}

export interface BatchVersionConflictItem<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    index: number
    row_key: string
    column: string | null
    row: TableRow<TCells>
}

export interface VersionConflict<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    message: string
    code: 'version_conflict'
    row: TableRow<TCells>
    conflicts?: BatchVersionConflictItem<TCells>[] | undefined
}

export interface ExportRequestPayload {
    format: string
    scope: 'filtered' | 'selected' | 'page'
    columns: string[]
    keys: string[]
    excluded_keys: string[]
    expected_count?: number | undefined
    xlsx_layout?: XlsxMultiSelectMode | undefined
    query: NonPaginatedTableQueryState & {
        sort?: SortClause[] | undefined
        page?: number | undefined
        per_page?: number | undefined
    }
}

export type ExportInitResponse =
    | {
          mode: 'download'
          filename: string | null
          blob: Blob
      }
    | {
          mode: 'sync'
          filename?: string | undefined
          download_url?: string | undefined
          blob?: Blob | undefined
      }
    | {
          mode: 'queued'
          export_id: string
          status: 'pending' | 'processing'
          status_url: string
          poll_interval_ms: number
      }

export interface ExportStatusResponse {
    export_id: string
    status: 'pending' | 'processing' | 'completed' | 'failed'
    processed_rows: number
    total_rows: number | null
    download_url: string | null
    error: string | null
}

export interface FilterOptionsResponse {
    options: Array<{
        value: string
        label: string
    }>
    has_more: boolean
}

export interface RowDetailSection {
    key: string
    title?: string | undefined
    tab?: string | undefined
    type: 'fields' | 'key_value' | 'stats' | 'sub_table' | 'component' | (string & {})
    data: Record<string, unknown>
}

export interface RowDetailPayload {
    row_key: string
    heading?: string | null | undefined
    version?: string | null | undefined
    sections: RowDetailSection[]
    actions: ActionSchema[]
    sub_tables?: Record<string, TableInitialPayload> | undefined
}

export interface ImportPreviewResponse {
    import_token: string
    headers: string[]
    detected_mapping: Record<string, string>
    detected_encoding: string
    detected_delimiter: string
    total_rows: number
    valid_rows: number
    invalid_rows: number
    sample_rows: Array<Record<string, unknown>>
    errors: Array<{
        row: number
        field: string
        message: string
    }>
    error_report_url?: string | null | undefined
}

export interface ImportCommitPayload {
    import_token: string
    mapping: Record<string, string>
    skip_invalid_rows: boolean
}

export type ImportCommitResponse =
    | {
          ok: boolean
          mode?: 'sync' | undefined
          imported: number
          updated: number
          skipped: number
          error_report_url?: string | null | undefined
      }
    | {
          mode: 'queued'
          import_id: string
          status: 'pending' | 'processing'
          status_url: string
          poll_interval_ms: number
      }

export interface ImportStatusResponse {
    import_id: string
    status: 'pending' | 'processing' | 'completed' | 'failed'
    processed_rows: number
    total_rows: number | null
    imported: number
    updated: number
    skipped: number
    error_report_url: string | null
    error: string | null
}

export type AiQueryIntent = 'auto' | 'query' | 'export' | 'schedule' | 'alert'

export interface AiConversationTurnWire {
    prompt: string
    applied_explanation: string
    applied_patch: AiQueryPatch
}

export interface AiQueryRequestPayload {
    prompt: string
    state: Partial<TableQueryState>
    merge_mode?: 'merge' | 'replace' | undefined
    intent?: AiQueryIntent | undefined
    history?: AiConversationTurnWire[] | undefined
    response_locale?: string | null | undefined
}

export interface AiPrefillChip {
    key: string
    label: string
    value_label: string
}

export interface AiExportPrefill {
    format: string
    scope: 'filtered' | 'selected' | 'page'
    columns?: string[] | undefined
    xlsx_layout?: XlsxMultiSelectMode | null | undefined
}

export interface AiScheduleCadencePrefill {
    preset: 'hourly' | 'daily' | 'weekdays' | 'weekly' | 'monthly'
    hour?: number | null | undefined
    minute: number
    day_of_week?: number | null | undefined
    day_of_month?: number | null | undefined
}

export interface AiSchedulePrefill {
    name?: string | null | undefined
    format: string
    columns?: string[] | undefined
    cadence: AiScheduleCadencePrefill
    timezone: string
    channel: string
    recipients: string[]
}

export type AiAlertOperator =
    | 'gt'
    | 'gte'
    | 'lt'
    | 'lte'
    | 'eq'
    | 'neq'
    | 'delta_gt'
    | 'delta_lt'
    | 'delta_pct_gt'
    | 'delta_pct_lt'

export interface AiAlertConditionPrefill {
    metric: string
    operator: AiAlertOperator
    threshold: number
    only_on_state_change: boolean
    notify_on_recovery: boolean
    cooldown_minutes: number
}

export interface AiAlertPrefill {
    name?: string | null | undefined
    condition: AiAlertConditionPrefill
    cadence: AiScheduleCadencePrefill
    timezone: string
    channel: string
    recipients: string[]
}

export interface AiWorkflowPrefill {
    kind: 'export' | 'schedule' | 'alert'
    chips: AiPrefillChip[]
    export?: AiExportPrefill | undefined
    schedule?: AiSchedulePrefill | undefined
    alert?: AiAlertPrefill | undefined
}

export interface AiProposedChipMeta {
    view_type?: string | undefined
    date_paginated?: boolean | undefined
    mode?: string | undefined
    start?: string | undefined
    end?: string | undefined
    period?: DatePeriod | null | undefined
    timezone?: string | undefined
}

export interface AiProposedChip {
    type:
        | 'search'
        | 'filter'
        | 'sort'
        | 'tab'
        | 'preset'
        | 'group_by'
        | 'mode'
        | 'date_window'
        | 'per_page'
        | 'view_option'
        | 'columns_visible'
        | 'columns_order'
        | 'columns_pinned'
        | 'columns_widths'
    key: string
    label: string
    value_label: string
    meta?: AiProposedChipMeta | undefined
}

export interface AiQueryPatch {
    search?: string | null | undefined
    filters?: Record<string, FilterValue> | undefined
    sort?: SortClause[] | undefined
    tab?: string | null | undefined
    filter_presets?: string[] | undefined
    group_by?: string | null | undefined
    mode?: string | undefined
    per_page?: number | undefined
    date_start?: string | null | undefined
    date_end?: string | null | undefined
    date_period?: DatePeriod | null | undefined
    view_options?: Record<string, string | number | boolean | null> | undefined
}

export interface AiQueryProposalResponse {
    proposal_id: string
    schema_hash: string
    patch: AiQueryPatch
    validated_state: TableQueryState
    applied_chips: AiProposedChip[]
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_fields: string[]
    cached: boolean
    /** Present ONLY in JSON when a validated workflow pre-fill was proposed; omitted otherwise. */
    prefill?: AiWorkflowPrefill | null | undefined
    response_locale?: string | null | undefined
    response_dir?: 'ltr' | 'rtl' | null | undefined
}

export interface AiSummaryRequestPayload {
    state: NonPaginatedTableQueryState
    prompt?: string | null | undefined
    response_locale?: string | null | undefined
}

export interface AiSummaryAnomaly {
    severity: 'info' | 'warning' | 'critical'
    title: string
    detail: string
    metric?: string | null | undefined
}

export interface AiSummaryResponse {
    headline: string
    bullets: string[]
    anomalies: AiSummaryAnomaly[]
    suggested_follow_ups: string[]
    based_on_row_count: number | null
    included_row_sample: boolean
    cached: boolean
    generated_at: string
    response_locale?: string | null | undefined
    response_dir?: 'ltr' | 'rtl' | null | undefined
}

export interface AiImportAssistRequestPayload {
    import_token: string
}

export interface AiImportMappingSuggestion {
    column_key: string
    suggested_header: string | null
    confidence: number
    reason: string
    source: 'ai' | 'heuristic'
}

export interface AiImportNormalizationSuggestion {
    column_key: string
    header: string
    kind:
        | 'trim'
        | 'lowercase'
        | 'uppercase'
        | 'date_format'
        | 'currency_strip'
        | 'boolean_map'
        | 'enum_map'
        | 'custom'
    description: string
    example_before?: string | null | undefined
    example_after?: string | null | undefined
    value_map?: Record<string, string> | undefined
}

export interface AiImportAssistResponse {
    import_token: string
    suggestions: AiImportMappingSuggestion[]
    normalizations: AiImportNormalizationSuggestion[]
    unmapped_headers: string[]
    warnings: string[]
    cached: boolean
    response_locale?: string | null | undefined
    response_dir?: 'ltr' | 'rtl' | null | undefined
}

export interface AiOutlierInvestigationRequestPayload {
    state: Partial<TableQueryState>
    prompt?: string | null | undefined
}

export type AiOutlierCardCategory =
    | 'numeric_outlier'
    | 'missing_data'
    | 'date_anomaly'
    | 'category_skew'
    | 'cross_column_inconsistency'

export interface AiOutlierInvestigationCard {
    id: string
    category: AiOutlierCardCategory
    severity: 'info' | 'warning' | 'critical'
    title: string
    explanation: string
    column_keys: string[]
    metric_badge: string | null
    estimated_row_count: number | null
    estimated_row_count_is_exact: boolean
    confidence: number
    patch: AiQueryPatch
    validated_state: TableQueryState
    applied_chips: AiProposedChip[]
}

export interface AiOutlierInvestigationResponse {
    investigation_id: string
    schema_hash: string
    status: 'findings' | 'clean'
    summary: string
    cards: AiOutlierInvestigationCard[]
    profiled_row_count: number | null
    profiled_column_count: number
    profile_truncated: boolean
    dropped_cards: string[]
    cached: boolean
    generated_at: string
}

export type AiWhatIfOperation =
    | 'discount_percent'
    | 'markup_percent'
    | 'multiply_percent'
    | 'add_constant'
    | 'set_constant'
    | 'cap_max'
    | 'floor_min'

export type AiWhatIfScopeApplication = 'active_view' | 'full_table'

export interface AiWhatIfSpecOverride {
    target_column: string
    operation: AiWhatIfOperation
    value: number
    clamp_min?: number | null | undefined
    clamp_max?: number | null | undefined
    scope_application?: AiWhatIfScopeApplication | undefined
    scope_patch?: AiQueryPatch | undefined
    group_by?: string | null | undefined
    scenario_label?: string | undefined
}

export interface AiWhatIfRequestPayload {
    prompt?: string | undefined
    state?: Partial<TableQueryState> | undefined
    spec_override?: AiWhatIfSpecOverride | undefined
}

export interface AiWhatIfMetricPair {
    before: string
    after: string
    delta: string
    delta_percent: number | null
    before_raw: number
    after_raw: number
    delta_raw: number
}

export interface AiWhatIfGroupBreakdown {
    key: string
    label: string
    is_other: boolean
    total_rows: number
    affected_rows: number
    unaffected_rows: number
    overall: AiWhatIfMetricPair
    affected_subset: AiWhatIfMetricPair
}

export interface AiWhatIfCurrencyResult {
    currency: string | null
    exponent: number
    in_cents: boolean
    total_rows: number
    affected_rows: number
    unaffected_rows: number
    null_target_rows: number
    overall: AiWhatIfMetricPair
    affected_subset: AiWhatIfMetricPair
    groups: AiWhatIfGroupBreakdown[]
}

export interface AiWhatIfHandoffs {
    filter_view: { available: boolean }
    batch_edit: {
        available: boolean
        prompt: string | null
        reason_unavailable?: string | null | undefined
    }
    bulk_action: {
        available: boolean
        prompt: string | null
        reason_unavailable?: string | null | undefined
    }
}

export interface AiWhatIfTargetFormat {
    in_cents: boolean
    decimals: number
    prefix: string | null
    suffix: string | null
    unit: string | null
    locale: string | null
}

export interface AiWhatIfSpecPayload extends AiWhatIfSpecOverride {
    scope_application: AiWhatIfScopeApplication
    scope_patch: AiQueryPatch
    scope_chips: AiProposedChip[]
    group_by: string | null
    available_dimensions: Array<{ key: string; label: string }>
}

export interface AiWhatIfSimulationResponse {
    simulation_id: string
    read_only: true
    target_column: string
    target_column_label: string
    target_kind: 'money' | 'number'
    target_format: AiWhatIfTargetFormat
    spec: AiWhatIfSpecPayload
    multi_currency: boolean
    combined_total_omitted_reason: 'heterogeneous_currencies' | null
    summary: AiWhatIfCurrencyResult | null
    currencies: AiWhatIfCurrencyResult[]
    group_by: { key: string; label: string } | null
    truncated: boolean
    evaluated_rows: number
    truncation_cap: number | null
    execution_mode: 'sql' | 'chunked_php'
    scenario_label: string
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_fields: string[]
    handoffs: AiWhatIfHandoffs
    cached: boolean
    computed_at: string
}

export interface AiSavedViewUiPatch {
    columns?: {
        visible?: string[] | undefined
        order?: string[] | undefined
        pinned?: {
            left?: string[] | undefined
            right?: string[] | undefined
        } | undefined
        widths?: Record<string, number> | undefined
    } | undefined
}

export interface AiSavedViewBlockedTarget {
    view_id: string
    name: string
    reason: 'preset' | 'locked' | 'not_owner'
}

export interface AiSavedViewClientViewSummary {
    id: string
    name: string
    group: string | null
}

export interface AiSavedViewRequestPayload {
    prompt: string
    active_view_id?: string | null | undefined
    state?: NonPaginatedTableQueryState | Partial<TableQueryState> | undefined
    ui_state?: {
        columns?: SavedViewStateSchema['columns'] | undefined
    } | undefined
    client_views?: AiSavedViewClientViewSummary[] | undefined
}

export interface AiSavedViewProposalResponse {
    proposal_id: string
    schema_hash: string
    operation: 'create' | 'update'
    target_view_id: string | null
    converted_from_update: boolean
    blocked_target: AiSavedViewBlockedTarget | null
    duplicate_source_view_id: string | null
    name: string
    group: string | null
    is_shared: boolean
    is_default: boolean
    is_pinned: boolean
    is_locked: boolean
    state_patch: AiQueryPatch
    ui_patch: AiSavedViewUiPatch
    proposed_state: SavedViewStateSchema
    applied_chips: AiProposedChip[]
    column_chips: AiProposedChip[]
    permissions: {
        can_share: boolean
        can_lock: boolean
    }
    quota: {
        used: number
        max: number
        remaining: number
    }
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_fields: string[]
    warnings: string[]
    cached: boolean
}

export type AiQuickCreateMergeMode = 'fill_empty' | 'overwrite'

export type AiQuickCreateFieldStatus =
    | 'filled'
    | 'needs_review'
    | 'missing_required'
    | 'rejected'
    | 'unchanged'

export interface AiQuickCreateRequestPayload {
    snippet: string
    existing_values?: Record<string, unknown> | undefined
    merge_mode?: AiQuickCreateMergeMode | undefined
}

export interface AiQuickCreateFieldMeta {
    field: string
    label: string
    status: AiQuickCreateFieldStatus
    value: unknown
    confidence: number
    source_excerpt: string | null
    normalized_note: string | null
    warnings: readonly string[]
    validation_errors: readonly string[]
}

export interface AiQuickCreateMissingField {
    field: string
    label: string
    reason: string
}

export interface AiQuickCreateProposalResponse {
    proposal_id: string
    schema_hash: string
    merge_mode: AiQuickCreateMergeMode
    values: Record<string, unknown>
    fields: Record<string, AiQuickCreateFieldMeta>
    validation_errors: Record<string, string[]>
    missing_required_fields: readonly AiQuickCreateMissingField[]
    dropped_fields: readonly string[]
    warnings: readonly string[]
    explanation: string
    confidence: number
    ready_to_create: boolean
    cached: boolean
}

export interface TabulaErrorPayload {
    message?: string | undefined
    error?: string | undefined
    code?: string | null | undefined
    provider?: string | null | undefined
    model?: string | null | undefined
    reason?: string | null | undefined
    detail?: string | null | undefined
    retry_after?: number | undefined
    errors?: Record<string, string[]> | undefined
    row?: TableRow | undefined
    conflicts?: BatchVersionConflictItem[] | undefined
    expected_count?: number | undefined
    actual_count?: number | undefined
    ambiguities?: string[] | undefined
    dropped_fields?: string[] | undefined
    quota?: { used: number; max: number } | undefined
}

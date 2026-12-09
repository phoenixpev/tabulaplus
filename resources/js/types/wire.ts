import type {
    ActionResultStatus,
    ActionSchema,
    DatePeriod,
    SemanticTone,
    TableDensity,
    TableSchema,
    WrapMode,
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
    ai_approval_triage?: string | null | undefined
    ai_diagnose?: string | null | undefined
    ai_chart_resolve?: string | null | undefined
    ai_prompts?: string | null | undefined
    ai_prompt_item?: string | null | undefined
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
    currency?: string | undefined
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
          state: Partial<TableQueryState>
          source?: SnapshotCreateSource | undefined
      }
    | {
          operation: 'audit_ai_brief_copy'
          format: AiBriefFormat
          included_snapshot: boolean
          snapshot_id?: string | null | undefined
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

export type AiBriefFormat = 'slack' | 'email' | 'markdown'

export type SnapshotCreateSource = 'views_bar' | 'ai_brief'

export interface CreateSnapshotResponse {
    ok: true
    snapshot_id: string
    url: string
    expires_at?: string | undefined
    ttl_days?: number | undefined
}

export interface AuditAiBriefCopyResponse {
    ok: true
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
    type: 'fields' | 'key_value' | 'stats' | 'sub_table' | 'component' | 'tabs' | (string & {})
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

export type AiRowDrillDownAction = 'open_detail' | 'focus_link_bus' | 'both'

export type AiPromptParameterType = 'string' | 'number' | 'date' | 'enum'

export interface AiPromptParameterOption {
    value: string
    label: string
}

export interface AiPromptParameterSchema {
    key: string
    label: string
    type: AiPromptParameterType
    required: boolean
    description?: string | null | undefined
    placeholder?: string | null | undefined
    default?: string | number | null | undefined
    min_length?: number | null | undefined
    max_length?: number | null | undefined
    min?: number | string | null | undefined
    max?: number | string | null | undefined
    step?: number | null | undefined
    options?: AiPromptParameterOption[] | undefined
    options_source?: { type: 'filter'; filter_key: string } | null | undefined
}

export interface AiPromptTemplateSchema {
    id: string
    title: string
    description: string | null
    category: string | null
    target: 'query' | 'summarize'
    template: string
    merge_mode: 'merge' | 'replace' | null
    parameters: AiPromptParameterSchema[]
    source: 'code' | 'stored'
    scope: 'code' | 'personal' | 'team'
    is_pinned: boolean
    can_edit: boolean
    can_delete: boolean
    owner_name: string | null
    visible_to_roles?: string[] | null | undefined
    shared_with_teams?: string[] | null | undefined
    shared_with_users?: string[] | null | undefined
    created_at?: string | null | undefined
    updated_at?: string | null | undefined
}

export interface AiPromptLibraryListResponse {
    prompts: AiPromptTemplateSchema[]
    can_save: boolean
    can_share: boolean
    max_saved_prompts: number
    owned_count: number
}

export interface AiPromptSavePayload {
    title: string
    description?: string | null | undefined
    category?: string | null | undefined
    target: 'query' | 'summarize'
    template: string
    merge_mode?: 'merge' | 'replace' | null | undefined
    parameters: Array<{
        key: string
        label?: string | undefined
        type: AiPromptParameterType
        required?: boolean | undefined
        description?: string | null | undefined
        placeholder?: string | null | undefined
        default?: string | number | null | undefined
        min_length?: number | null | undefined
        max_length?: number | null | undefined
        min?: number | string | null | undefined
        max?: number | string | null | undefined
        step?: number | null | undefined
        options?: AiPromptParameterOption[] | undefined
        options_source?: { type: 'filter'; filter_key: string } | null | undefined
    }>
    scope?: 'personal' | 'team' | undefined
    is_pinned?: boolean | undefined
    visible_to_roles?: string[] | null | undefined
    shared_with_teams?: string[] | null | undefined
    shared_with_users?: string[] | null | undefined
}

export interface AiPromptMutationResponse {
    ok: boolean
    prompt: AiPromptTemplateSchema
}

export interface AiPromptDeleteResponse {
    ok: boolean
    deleted_id: string
}

export interface AiQueryRequestPayload {
    prompt?: string | undefined
    template_id?: string | undefined
    template_params?: Record<string, string | number | null> | undefined
    state: Partial<TableQueryState>
    merge_mode?: 'merge' | 'replace' | undefined
    linked_tables?: string[] | undefined
}

export interface AiRowDrillDownRulePayload {
    action: AiRowDrillDownAction
    detail_tab: string | null
    sub_table_key: string | null
    target_linked_tables: string[]
    rule_chips: AiProposedChip[]
}

export interface AiRowDrillDownSummaryCell {
    key: string
    label: string
    value: string
}

export interface AiRowDrillDownTargetPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    key: string
    primary_label: string
    summary_cells: AiRowDrillDownSummaryCell[]
    presentation: 'inline' | 'slide_over' | null
    detail_tab: string | null
    detail_tab_label: string | null
    sub_table_key: string | null
    sub_table_label: string | null
    linked_tables: Array<{ key: string; label: string }>
    row: TableRow<TCells>
}

export interface AiRowDrillDownProposalPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    matched: boolean
    has_more_matches: boolean
    rule: AiRowDrillDownRulePayload
    target: AiRowDrillDownTargetPayload<TCells> | null
}

export type AiChartType = 'bar' | 'line' | 'area' | 'donut'
export type AiChartDateBucket = 'day' | 'week' | 'month' | 'quarter' | 'year'
export type AiChartAggregate = 'count' | 'sum' | 'avg' | 'min' | 'max'

export interface AiChartProposalSpec {
    key: string
    chart_type: AiChartType
    pie_style?: boolean | undefined
    title: string
    x_column: string
    date_bucket: AiChartDateBucket | null
    aggregate: AiChartAggregate
    metric_column: string | null
    series_column: string | null
    limit: number
    include_other: boolean
    sort_direction: 'asc' | 'desc'
    matched_row_group_key?: string | null | undefined
}

export interface AiCurrencyWarning {
    code: 'mixed_currencies_split' | 'mixed_currencies_blocked' | 'mixed_currencies_per_bucket'
    message: string
    detected_currencies: string[]
    currency_column: string
    currency_filter_key: string | null
}

export interface AiChartPreviewPayload {
    series: TableChartSeries | null
    multi_series: TableChartSeries[]
    currency_status: 'not_applicable' | 'single' | 'split' | 'blocked' | 'per_bucket'
    currency_warning: AiCurrencyWarning | null
    truncated: boolean
    bucket_count: number
    based_on_row_count: number | null
}

export type AiProposedChipType =
    | 'search'
    | 'filter'
    | 'sort'
    | 'tab'
    | 'preset'
    | 'group_by'
    | 'mode'
    | 'date_window'
    | 'chart'

export interface AiProposedChip {
    type: AiProposedChipType
    key: string
    label: string
    value_label: string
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
}

export interface AiQueryProposalResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    proposal_id: string
    schema_hash: string
    patch: AiQueryPatch
    chart_proposal?: AiChartProposalSpec | null | undefined
    chart_preview?: AiChartPreviewPayload | null | undefined
    validated_state: TableQueryState
    applied_chips: AiProposedChip[]
    row_drill_down?: AiRowDrillDownProposalPayload<TCells> | null | undefined
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_fields: string[]
    cached: boolean
}

export interface AiChartResolveRequestPayload {
    spec: Omit<
        AiChartProposalSpec,
        'key' | 'matched_row_group_key' | 'pie_style' | 'chart_type'
    > & {
        chart_type: AiChartType | 'pie'
    }
    state: Partial<TableQueryState>
}

export interface AiChartResolveResponse {
    chart_proposal: AiChartProposalSpec
    chart_preview: AiChartPreviewPayload
}

export interface AiSummaryRequestPayload {
    state: NonPaginatedTableQueryState
    prompt?: string | null | undefined
    template_id?: string | undefined
    template_params?: Record<string, string | number | null> | undefined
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
}

export interface AiApprovalTriageRequestPayload {
    prompt?: string | null | undefined
    state: NonPaginatedTableQueryState
    force_refresh?: boolean | undefined
}

export type AiApprovalPriorityCategory =
    | 'sla_breach'
    | 'high_value'
    | 'quorum_waiting'
    | 'maker_checker_blocked'
    | 'delegated'
    | 'stage_bottleneck'

export interface AiApprovalCurrencyTotal {
    currency: string
    count: number
    sum: number
    overdue_count: number
    overdue_sum: number
    max?: number | undefined
    avg?: number | undefined
    high_value_count: number
    high_value_threshold: number | null
}

export interface AiApprovalTriageStageMetric {
    stage_key: string
    stage_label: string
    actionable_count: number
    overdue_count: number
    due_soon_count: number
    quorum_in_progress_count: number
    maker_blocked_count: number
    already_voted_count: number
    amount_by_currency: AiApprovalCurrencyTotal[]
}

export interface AiApprovalPromptThresholdBucket {
    operator: 'gte' | 'gt' | 'lte' | 'lt'
    min_or_max_amount: number
    currency: string | null
    actionable_count: number
    overdue_count: number
    sum: number
}

export interface AiApprovalTriageMetrics {
    pending_my_approval: number
    overdue_sla_count: number
    due_soon_sla_count: number
    due_soon_window_hours: number
    max_overdue_hours: number | null
    oldest_pending_hours: number | null
    blocked_by_maker_checker_count: number
    break_glass_eligible_count: number
    already_voted_by_actor_count: number
    delegated_actionable_count: number
    quorum_in_progress_count: number
    other_stage_pending_count?: number | undefined
    total_pending_visible: number
    evaluated_pending_rows: number
    is_truncated: boolean
    amount_totals_by_currency: AiApprovalCurrencyTotal[]
    stage_breakdown: AiApprovalTriageStageMetric[]
    prompt_threshold_bucket?: AiApprovalPromptThresholdBucket | null | undefined
}

export interface AiApprovalPriorityCallout {
    id: string
    category: AiApprovalPriorityCategory
    severity: 'critical' | 'warning' | 'info'
    title: string
    detail: string
    metric?: string | null | undefined
    filter_chip_id?: string | null | undefined
}

export interface AiApprovalFilterChip {
    id: string
    label: string
    description: string
    tone: 'danger' | 'warning' | 'info' | 'neutral'
    estimated_count: number | null
    merge_mode: 'merge' | 'replace'
    patch: AiQueryPatch
    applied_chips: AiProposedChip[]
}

export interface AiApprovalReviewHandoff {
    mode: 'feat14_confirm_modal' | 'feat03_filter_and_select'
    action_key: string
    action_label: string
    scope: 'bulk'
    cta_label: string
    eligible_count_estimate: number
    allows_partial_failures: boolean
    maker_checker_enforced: boolean
    target_query: AiQueryPatch
    triage_handoff_token: string | null
}

export interface AiApprovalTriageResponse {
    chain_key: string
    headline: string
    bullets: string[]
    priority_callouts: AiApprovalPriorityCallout[]
    filter_chips: AiApprovalFilterChip[]
    handoff: AiApprovalReviewHandoff | null
    metrics: AiApprovalTriageMetrics
    dropped_fields: string[]
    pii_free_aggregates_only: true
    cached: boolean
    generated_at: string
}

export type AiDiagnosticMode = 'missing_record' | 'action_eligibility'

export type AiDiagnosticActionScope = 'bulk' | 'row' | 'detail' | 'selection'

export interface AiDiagnosticLookupClause {
    column: string
    operator: 'eq' | 'contains' | 'starts_with'
    value: string
}

export interface AiDiagnosticRequestPayload {
    mode?: AiDiagnosticMode | null | undefined
    prompt?: string | null | undefined
    state?: Partial<TableQueryState> | undefined
    lookup?: AiDiagnosticLookupClause[] | undefined
    row_keys?: string[] | undefined
    action_key?: string | null | undefined
    action_scope?: AiDiagnosticActionScope | null | undefined
    select_all_matching?: boolean | undefined
}

export type AiDiagnosticStatus =
    | 'blocked'
    | 'already_visible'
    | 'not_found_in_scope'
    | 'ambiguous_lookup'
    | 'lookup_unresolved'
    | 'eligible'
    | 'action_unresolved'

export type AiDiagnosticBlockerCategory =
    | 'tab'
    | 'search'
    | 'filter'
    | 'query_builder_rule'
    | 'filter_preset'
    | 'trashed'
    | 'date_window'
    | 'combined_filters'
    | 'action_unauthorized_schema'
    | 'row_unselectable'
    | 'selection_cohort_mismatch'
    | 'action_ineligible'
    | 'action_cohort_mismatch'
    | 'action_unauthorized_row'
    | 'row_locked'
    | 'maker_checker_blocked'
    | 'approval_stage_blocked'
    | 'approval_quorum_voted'
    | 'approval_status_invalid'
    | 'batch_limit_exceeded'
    | 'record_not_in_scope'

export interface AiDiagnosticBlocker {
    id: string
    category: AiDiagnosticBlockerCategory
    severity: 'blocking' | 'warning' | 'info'
    title: string
    reason: string
    remediation_hint: string | null
    target_key: string | null
    expected_value: string | null
    actual_value: string | null
    redacted: boolean
    affected_row_keys: string[]
    meta: Record<string, unknown>
}

export interface AiDiagnosticSelectionPatch {
    operation: 'deselect_rows' | 'keep_rows'
    row_keys: string[]
}

export interface AiDiagnosticRemediation {
    id: string
    kind: 'query_patch' | 'selection_patch'
    label: string
    primary: boolean
    verified: boolean
    query_patch: AiQueryPatch | null
    validated_state: TableQueryState | null
    selection_patch: AiDiagnosticSelectionPatch | null
}

export interface AiDiagnosticRowReport {
    row_key: string
    row_label: string
    eligible: boolean
    blocker_ids: string[]
    reasons: string[]
}

export interface AiDiagnosticResponse {
    diagnostic_id: string
    mode: AiDiagnosticMode
    status: AiDiagnosticStatus
    headline: string
    summary: string
    resolved_lookup: AiDiagnosticLookupClause[]
    resolved_action: { key: string; label: string; scope: string } | null
    matched_count: number
    blockers: AiDiagnosticBlocker[]
    remediations: AiDiagnosticRemediation[]
    row_diagnostics: AiDiagnosticRowReport[]
    used_ai: boolean
    cached: boolean
    generated_at: string
}

export type AiTokenBudgetScope =
    | 'user_daily'
    | 'user_monthly'
    | 'tenant_daily'
    | 'tenant_monthly'

export interface TabulaErrorPayload {
    message?: string | undefined
    error?: string | undefined
    code?: string | null | undefined
    provider?: string | null | undefined
    model?: string | null | undefined
    reason?: string | null | undefined
    detail?: string | null | undefined
    retry_after?: number | undefined
    scope?: AiTokenBudgetScope | null | undefined
    reset_at?: string | null | undefined
    errors?: Record<string, string[]> | undefined
    row?: TableRow | undefined
    conflicts?: BatchVersionConflictItem[] | undefined
    expected_count?: number | undefined
    actual_count?: number | undefined
    ambiguities?: string[] | undefined
    dropped_fields?: string[] | undefined
}

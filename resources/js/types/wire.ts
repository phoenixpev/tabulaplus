import type {
    AlertConditionInput,
    ScheduleCadenceConfig,
    TestAlertConditionInput,
} from './automations'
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

export interface ExportQuotaBucketStatus {
    scope: 'actor' | 'tenant'
    metric: 'rows' | 'jobs'
    window_seconds: number
    limit: number
    used: number
    remaining: number
    reset_at: string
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
    export_quota?: readonly ExportQuotaBucketStatus[] | null | undefined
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
    | {
          operation: 'list_schedules'
      }
    | {
          operation: 'create_schedule'
          name: string
          saved_view_id?: string | null | undefined
          state: SavedViewStateSchema
          format: string
          columns?: string[] | undefined
          cadence: ScheduleCadenceConfig
          timezone: string
          channel: string
          recipients?: string[] | undefined
      }
    | {
          operation: 'update_schedule'
          schedule_id: string
          name?: string | undefined
          saved_view_id?: string | null | undefined
          detached_from_view?: boolean | undefined
          state?: SavedViewStateSchema | undefined
          format?: string | undefined
          columns?: string[] | undefined
          cadence?: ScheduleCadenceConfig | undefined
          timezone?: string | undefined
          channel?: string | undefined
          recipients?: string[] | undefined
      }
    | {
          operation: 'delete_schedule'
          schedule_id: string
      }
    | {
          operation: 'toggle_schedule'
          schedule_id: string
          is_enabled: boolean
      }
    | {
          operation: 'run_schedule_now'
          schedule_id: string
      }
    | {
          operation: 'list_alerts'
      }
    | {
          operation: 'create_alert'
          name: string
          saved_view_id?: string | null | undefined
          state: SavedViewStateSchema
          condition: AlertConditionInput
          cadence: ScheduleCadenceConfig
          timezone: string
          channel: string
          recipients?: string[] | undefined
      }
    | {
          operation: 'update_alert'
          alert_id: string
          name?: string | undefined
          saved_view_id?: string | null | undefined
          detached_from_view?: boolean | undefined
          state?: SavedViewStateSchema | undefined
          condition?: AlertConditionInput | undefined
          cadence?: ScheduleCadenceConfig | undefined
          timezone?: string | undefined
          channel?: string | undefined
          recipients?: string[] | undefined
      }
    | {
          operation: 'delete_alert'
          alert_id: string
      }
    | {
          operation: 'toggle_alert'
          alert_id: string
          is_enabled: boolean
      }
    | {
          operation: 'test_alert'
          saved_view_id?: string | null | undefined
          state: SavedViewStateSchema
          condition: TestAlertConditionInput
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
    reason_code?: string | null | undefined
    reason_note?: string | null | undefined
}

export interface ExportApprovalMeta {
    status: 'pending_approval' | 'approved' | 'rejected' | 'expired'
    expires_at: string | null
    decided_at?: string | null | undefined
    rejection_reason?: string | null | undefined
    can_approve?: boolean | undefined
    approve_url?: string | null | undefined
    reject_url?: string | null | undefined
}

export interface ExportQuotaExceededDetail {
    scope: 'actor' | 'tenant'
    metric: 'rows' | 'jobs'
    window_seconds: number
    limit: number
    used: number
    remaining: number
    requested: number
    reset_at: string
}

export interface ExportQuotaExceededPayload {
    message: string
    code: 'export_quota_exceeded'
    retry_after: number
    quota: ExportQuotaExceededDetail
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
          fingerprint?: string | null | undefined
      }
    | {
          mode: 'pending_approval'
          export_id: string
          status: 'pending_approval'
          status_url: string
          poll_interval_ms: number
          fingerprint?: string | null | undefined
          approval: ExportApprovalMeta
      }

export interface ExportStatusResponse {
    export_id: string
    status:
        | 'pending'
        | 'processing'
        | 'completed'
        | 'failed'
        | 'pending_approval'
        | 'rejected'
        | 'expired'
    processed_rows: number
    total_rows: number | null
    download_url: string | null
    error: string | null
    fingerprint?: string | null | undefined
    approval?: ExportApprovalMeta | null | undefined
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

export interface ImportDetectedSheet {
    name: string
    role: 'primary' | 'child' | 'matrix' | 'lookup' | 'ignored'
    target_key?: string | null | undefined
    total_rows: number
    valid_rows: number
    invalid_rows: number
}

export interface ImportPreviewError {
    sheet?: string | null | undefined
    row: number
    field: string
    message: string
}

export interface ImportPreviewResponse {
    import_token: string
    headers: string[]
    detected_mapping: Record<string, string>
    detected_slot_mappings?: Record<string, string[]> | undefined
    detected_sheets?: ImportDetectedSheet[] | undefined
    detected_layout?: XlsxMultiSelectMode | 'mixed' | undefined
    detected_encoding: string
    detected_delimiter: string
    total_rows: number
    valid_rows: number
    invalid_rows: number
    sample_rows: Array<Record<string, unknown>>
    errors: ImportPreviewError[]
    error_report_url?: string | null | undefined
}

export interface ImportCommitPayload {
    import_token: string
    mapping: Record<string, string>
    slot_mappings?: Record<string, string[]> | undefined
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

export interface TabulaErrorPayload {
    message?: string | undefined
    code?: string | null | undefined
    errors?: Record<string, string[]> | undefined
    row?: TableRow | undefined
    conflicts?: BatchVersionConflictItem[] | undefined
    expected_count?: number | undefined
    actual_count?: number | undefined
    retry_after?: number | undefined
    quota?: ExportQuotaExceededDetail | undefined
}

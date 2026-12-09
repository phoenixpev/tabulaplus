import type {
    AlertConditionInput,
    ScheduleCadenceConfig,
    TestAlertConditionInput,
} from './automations'
import type {
    ActionResultStatus,
    ActionSchema,
    CuratedPaletteToken,
    DatePeriod,
    FormattingEmphasis,
    FormattingFontWeight,
    FormattingIndicatorIcon,
    FormattingOperator,
    FormattingScope,
    FormattingTextDecoration,
    FormulaColumnMetaSchema,
    FormulaOutputFormat,
    SemanticTone,
    TableDensity,
    TableSchema,
    TreeLoadStrategy,
    TreeRollupScope,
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

export interface TreePaginationMeta {
    strategy: TreeLoadStrategy
    max_depth: number
    truncated: boolean
    total_nodes?: number | null | undefined
    matched_count?: number | null | undefined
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
    tree?: TreePaginationMeta | null | undefined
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
    tree?: TreePaginationMeta | null | undefined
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
    tree?: TreePaginationMeta | null | undefined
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
    tree?: TreePaginationMeta | null | undefined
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

export interface ConditionalFormattingConditionLeaf {
    field: string
    operator: FormattingOperator
    value_type?: 'literal' | 'column' | undefined
    value?:
        | string
        | number
        | boolean
        | readonly string[]
        | readonly [string | number, string | number]
        | null
        | undefined
    compare_column?: string | null | undefined
}

export interface ConditionalFormattingConditionGroup {
    combinator: 'and' | 'or'
    rules: Array<ConditionalFormattingConditionLeaf | ConditionalFormattingConditionGroup>
}

export interface ConditionalFormattingIndicator {
    type: 'dot' | 'icon' | 'badge'
    icon?: FormattingIndicatorIcon | null | undefined
    label?: string | null | undefined
}

export interface ConditionalFormattingStyle {
    tone?: SemanticTone | null | undefined
    palette?: CuratedPaletteToken | null | undefined
    emphasis?: FormattingEmphasis | undefined
    font_weight?: FormattingFontWeight | null | undefined
    text_decoration?: FormattingTextDecoration | null | undefined
    indicator?: ConditionalFormattingIndicator | null | undefined
    tooltip?: string | null | undefined
}

export interface ConditionalFormattingRule {
    id: string
    name: string
    enabled: boolean
    priority: number
    scope: FormattingScope
    target_column: string | null
    condition: ConditionalFormattingConditionGroup
    style: ConditionalFormattingStyle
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
    formatting_rules?: ConditionalFormattingRule[] | undefined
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
        formatting_rules?: ConditionalFormattingRule[] | undefined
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
    action_preview?: string | null | undefined
    action_modal: string | null
    action_status: string | null
    export: string | null
    import_template: string | null
    import_preview: string | null
    import: string | null
    filter_options: string | null
    row_details: string | null
    tree_children?: string | null | undefined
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
    disabled_reason?: string | null | undefined
}

export interface CellMetaEntry {
    tone?: SemanticTone | null | undefined
    tooltip?: string | null | undefined
}

export interface GanttRowMeta {
    resource_key: string
    resource_label: string
    is_milestone: boolean
    progress: number | null
    effort: number | null
    depends_on: readonly string[]
    can_reschedule: boolean
    can_resize: boolean
    can_reassign: boolean
}

export type CellMeta = CellMetaEntry

export interface TreeRollupCellValue {
    value: number | string | null
    formatted?: string | null | undefined
    aggregate: 'sum' | 'count' | 'min' | 'max' | 'avg' | 'custom'
    label?: string | null | undefined
    scope: TreeRollupScope
}

export interface TreeRowMeta {
    parent_key: string | null
    depth: number
    has_children: boolean
    children_count: number | null
    is_leaf: boolean
    expanded: boolean
    matched: boolean
    is_ancestor_context: boolean
    depth_capped: boolean
    can_reparent: boolean
    can_accept_children: boolean
    ancestor_keys?: readonly string[] | undefined
    rollups?: Record<string, TreeRollupCellValue> | undefined
}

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
    _tree?: TreeRowMeta | undefined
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
    affected_rows?: TableRow<TCells>[] | undefined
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
          formatting_rules?: ConditionalFormattingRule[] | undefined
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
          state: TableQueryState & {
              formatting_rules?: ConditionalFormattingRule[] | undefined
          }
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
    | {
          operation: 'reparent_row'
          row_key: string
          target_parent_key: string | null
          position?: 'inside' | 'before' | 'after' | undefined
          sibling_key?: string | null | undefined
          version?: string | null | undefined
      }
    | {
          operation: 'view_mode_action'
          mode: string
          action: string
          row_key: string
          payload: Record<string, unknown>
          version?: string | null | undefined
      }
    | {
          operation: 'validate_formula'
          expression: string
          format: FormulaOutputFormat
          decimals?: number | undefined
          currency?: string | null | undefined
          suffix?: string | null | undefined
          sql_sortable?: boolean | undefined
      }
    | {
          operation: 'save_formula_column'
          key?: string | undefined
          label: string
          expression: string
          format: FormulaOutputFormat
          decimals?: number | undefined
          currency?: string | null | undefined
          suffix?: string | null | undefined
          sql_sortable?: boolean | undefined
      }
    | {
          operation: 'update_formula_column'
          formula_id: string
          label: string
          expression: string
          format: FormulaOutputFormat
          decimals?: number | undefined
          currency?: string | null | undefined
          suffix?: string | null | undefined
          sql_sortable?: boolean | undefined
      }
    | {
          operation: 'delete_formula_column'
          formula_id: string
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
    affected_rows?: TableRow<TCells>[] | undefined
    undo?: UndoTokenSchema | null | undefined
    meta: Record<string, unknown>
}

export interface TreeChildrenResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    parent_key: string
    depth: number
    data: TableRow<TCells>[]
    meta: {
        current_page: number
        per_page: number
        total: number | null
        has_more: boolean
    }
}

export interface ReparentRowResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    ok: true
    status: 'success' | 'info' | 'warning'
    message: string | null
    refresh: 'row' | 'table' | 'none'
    row: TableRow<TCells> | null
    affected_rows: TableRow<TCells>[]
    undo: UndoTokenSchema | null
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

export interface BulkActionDryRunPayload {
    scope: 'bulk'
    action: string
    select_all_matching: boolean
    keys: string[]
    excluded_keys: string[]
    cohort?: Record<string, unknown> | undefined
    query?: NonPaginatedTableQueryState | undefined
    input: Record<string, unknown>
}

export interface DryRunSkippedReason {
    code: string
    label: string
    count: number
}

export interface DryRunImpactItem {
    key: string
    label: string
    value: number | string | Record<string, number> | null
    formatted?: string | null | undefined
    format?: 'number' | 'money' | 'percent' | 'text' | undefined
    currency?: string | null | undefined
    in_cents?: boolean | undefined
    tone?: SemanticTone | undefined
    help?: string | null | undefined
}

export interface DryRunMessageItem {
    code: string
    severity: 'info' | 'warning' | 'blocker'
    message: string
}

export interface DryRunSampleColumn {
    key: string
    label: string
}

export interface DryRunSampleRow {
    _key: string
    cells: Record<string, unknown>
}

export interface BulkActionDryRunResponse {
    ok: true
    action: string
    eligible_count: number
    skipped_count: number
    total_matched_count: number
    evaluated_count: number
    is_sampled: boolean
    evaluation_mode: 'sql_exact' | 'row_scan_exact' | 'row_scan_capped'
    will_queue: boolean
    can_execute: boolean
    skipped_reasons: DryRunSkippedReason[]
    impacts: DryRunImpactItem[]
    sample_columns: DryRunSampleColumn[]
    sample_rows: DryRunSampleRow[]
    warnings: DryRunMessageItem[]
    blockers: DryRunMessageItem[]
    impact_token: string
    expires_at: string
    state_hash: string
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
          impact_token?: string | undefined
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
    formatting_rules?: ConditionalFormattingRule[] | undefined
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
    code: 'selection_drift' | 'preview_expired' | 'preview_stale'
    expected_count: number
    actual_count: number
    drift_reason?: 'count_changed' | 'state_changed' | 'selection_changed' | 'preview_expired' | 'input_changed' | undefined
    preview_required?: boolean | undefined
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
    type:
        | 'fields'
        | 'key_value'
        | 'stats'
        | 'sub_table'
        | 'component'
        | 'approval_trail'
        | (string & {})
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

export type ApprovalRequestStatus = 'pending' | 'approved' | 'rejected' | 'cancelled'

export interface ApprovalStatusCellValue {
    status: ApprovalRequestStatus
    submission_attempt?: number | undefined
    current_stage_key: string | null
    current_stage_label: string | null
    stage_index: number
    total_stages: number
    quorum_current: number
    quorum_required: number
    due_at: string | null
    is_overdue: boolean
    overdue_seconds: number
    can_act: boolean
    maker_blocked: boolean
    external_driver?: string | null | undefined
    external_reference_id?: string | null | undefined
    external_reference_url?: string | null | undefined
    tone: SemanticTone
}

export type ApprovalStageState = 'approved' | 'rejected' | 'active' | 'pending' | 'skipped'

export interface ApprovalTrailStageItem {
    key: string
    label: string
    state: ApprovalStageState
    quorum_current: number
    quorum_required: number
    started_at: string | null
    due_at: string | null
    completed_at: string | null
    is_overdue: boolean
    overdue_seconds: number
    can_act: boolean
}

export interface ApprovalTrailStepItem {
    id: string
    submission_attempt: number
    stage_key: string
    stage_label: string
    stage_attempt: number
    decision: 'submit' | 'withdraw' | 'approve' | 'reject' | 'return' | 'skip'
    actor_label: string
    delegated_from_label: string | null
    is_break_glass: boolean
    break_glass_reason: string | null
    comment: string | null
    decided_at: string
}

export interface ApprovalTrailSectionData {
    chain_key: string
    status: ApprovalRequestStatus
    submission_attempt: number
    submitted_by_label?: string | null | undefined
    submitted_at?: string | null | undefined
    submission_note?: string | null | undefined
    external_driver?: string | null | undefined
    external_reference_id?: string | null | undefined
    external_reference_url?: string | null | undefined
    current_stage_key: string | null
    show_pending_stages: boolean
    show_sla: boolean
    stages: ApprovalTrailStageItem[]
    steps: ApprovalTrailStepItem[]
    maker_checker?:
        | {
              blocked: boolean
              can_break_glass: boolean
              reason: string | null
          }
        | null
        | undefined
}

export interface ActionSubmissionResultMeta {
    driver: string
    status: 'submitted' | 'resubmitted' | 'withdrawn' | 'skipped' | 'failed'
    submission_attempt?: number | undefined
    external_id?: string | null | undefined
    external_url?: string | null | undefined
    stage_key?: string | null | undefined
    due_at?: string | null | undefined
}

export interface ActionPartialFailureItem {
    row_key: string
    label?: string | null | undefined
    code:
        | 'maker_checker_violation'
        | 'stage_unauthorized'
        | 'already_decided'
        | 'already_submitted'
        | 'external_driver_error'
        | 'ineligible'
        | 'conflict'
        | (string & {})
    message: string
}

export interface ActionPartialFailureMeta {
    succeeded_count: number
    failed_count: number
    total_count: number
    partial_failures: ActionPartialFailureItem[]
    truncated_failure_count?: number | undefined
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

export interface FormulaDiagnosticSchema {
    code: string
    offset: number
    length: number
    sql_compilable?: boolean | undefined
    message?: string | undefined
}

export interface ValidateFormulaResponse {
    ok: true
    valid: boolean
    referenced_columns: string[]
    sql_compilable: boolean
    sql_non_compilable_reason: string | null
    preview_value: unknown
    preview_formatted: string | null
    diagnostic: FormulaDiagnosticSchema | null
}

export interface SaveFormulaColumnResponse {
    ok: true
    formula: FormulaColumnMetaSchema
    schema_hash: string
}

export interface DeleteFormulaColumnResponse {
    ok: true
    deleted_id: string
    schema_hash: string
}

export interface TabulaErrorPayload {
    message?: string | undefined
    code?: string | null | undefined
    errors?: Record<string, string[]> | undefined
    formula_diagnostic?: FormulaDiagnosticSchema | undefined
    row?: TableRow | undefined
    conflicts?: BatchVersionConflictItem[] | undefined
    expected_count?: number | undefined
    actual_count?: number | undefined
    retry_after?: number | undefined
    quota?: ExportQuotaExceededDetail | undefined
    drift_reason?: 'count_changed' | 'state_changed' | 'selection_changed' | 'preview_expired' | 'input_changed' | undefined
    preview_required?: boolean | undefined
}

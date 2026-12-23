import type {
    AlertConditionInput,
    ScheduleCadenceConfig,
    TestAlertConditionInput,
} from './automations'
import type {
    ActionConfirmConfig,
    ActionFieldSchema,
    ActionResultStatus,
    ActionSchema,
    ActionVariant,
    ColumnAlignment,
    ComparisonFormat,
    ComparisonMode,
    ComparisonPolarity,
    CuratedPaletteToken,
    DatePeriod,
    DuplicateDisposition,
    FeedFormat,
    FormattingEmphasis,
    FormattingFontWeight,
    FormattingIndicatorIcon,
    FormattingOperator,
    FormattingScope,
    FormattingTextDecoration,
    FormulaColumnMetaSchema,
    FormulaOutputFormat,
    FxFallbackBehavior,
    FxRateMode,
    ImportMappingProfile,
    ImportMatchMode,
    ImportTransformRule,
    MergeFieldStrategy,
    PdfOrientation,
    PdfPaperSize,
    PivotCalculation,
    PivotMeasureSchema,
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
    ViewOptionValue,
} from './state'
import type { TableHygieneSummaryPayload, TableRowHygieneMeta } from './hygiene'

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

export type ComparisonDirection = 'up' | 'down' | 'flat' | 'none'

export type ComparisonSentiment = 'positive' | 'negative' | 'neutral'

export type ComparisonMetricStatus =
    | 'ok'
    | 'zero_baseline'
    | 'new'
    | 'capped'
    | 'missing_current'
    | 'currency_mismatch'

export interface ComparisonSparklinePayload {
    buckets: number
    values: readonly (number | null)[]
    labels?: readonly string[] | undefined
    min: number | null
    max: number | null
    trend: ComparisonDirection
}

export interface ComparisonMetricPayload {
    current: number | null
    prior: number | null
    delta: number | null
    delta_percent: number | null
    direction: ComparisonDirection
    sentiment: ComparisonSentiment
    status: ComparisonMetricStatus
    polarity?: ComparisonPolarity | undefined
    format?: ComparisonFormat | undefined
    sparkline?: ComparisonSparklinePayload | null | undefined
}

export interface MultiCurrencyComparisonPayload {
    by_currency: Record<string, ComparisonMetricPayload>
    polarity?: ComparisonPolarity | undefined
    format?: ComparisonFormat | undefined
    sparkline_omitted_reason?: 'multi_currency' | null | undefined
}

export type SummaryComparisonPayload = ComparisonMetricPayload | MultiCurrencyComparisonPayload

export interface ComparisonMeta {
    active: boolean
    mode: ComparisonMode
    inactive_reason?:
        | 'off'
        | 'no_active_date_range'
        | 'open_ended_date_range'
        | 'unsupported_datasource'
        | null
        | undefined
    source?: 'date_filter' | 'date_window' | 'default_window' | null | undefined
    current_start?: string | null | undefined
    current_end?: string | null | undefined
    current_label?: string | null | undefined
    compare_start?: string | null | undefined
    compare_end?: string | null | undefined
    compare_label?: string | null | undefined
    span_days?: number | null | undefined
}

export interface FxRateQuoteMeta {
    from: string
    to: string
    rate: string
    source: string
    as_of: string
    stale: boolean
}

export interface TableFxMeta {
    active: boolean
    reporting_currency: string | null
    rate_mode: FxRateMode
    fallback_behavior: FxFallbackBehavior
    rates_used: readonly FxRateQuoteMeta[]
    rates_used_truncated?: boolean | undefined
    missing_rates: readonly string[]
    unconvertible_count: number
    stale: boolean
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
    comparison?: ComparisonMeta | null | undefined
    fx?: TableFxMeta | null | undefined
    groups_truncated?: boolean | undefined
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
    comparison?: ComparisonMeta | null | undefined
    fx?: TableFxMeta | null | undefined
    groups_truncated?: boolean | undefined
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
    comparison?: ComparisonMeta | null | undefined
    fx?: TableFxMeta | null | undefined
    groups_truncated?: boolean | undefined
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
    comparison?: ComparisonMeta | null | undefined
    fx?: TableFxMeta | null | undefined
    groups_truncated?: boolean | undefined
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
    wrap_modes?: Record<string, WrapMode> | undefined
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

/**
 * Session-only rule. Never persisted; `transient` is stripped before any save call.
 * Declared separately so the persisted ConditionalFormattingRule stays unchanged.
 */
export type TransientConditionalFormattingRule = ConditionalFormattingRule & {
    readonly transient: true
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
    compare?: ComparisonMode | null | undefined
    compare_start?: string | null | undefined
    compare_end?: string | null | undefined
    view_options?: Record<string, ViewOptionValue> | undefined
    currency?: string | null | undefined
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
    client_storage_scope: string | null
    prefill?: TablePrefillPayload | null | undefined
    export_quota?: readonly ExportQuotaBucketStatus[] | null | undefined
    hygiene?: TableHygieneSummaryPayload | null | undefined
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
    import_profiles?: string | null | undefined
    filter_options: string | null
    row_details: string | null
    row_history?: string | null | undefined
    row_history_snapshot?: string | null | undefined
    row_history_revert?: string | null | undefined
    reveal?: string | null | undefined
    reveal_copy?: string | null | undefined
    tree_children?: string | null | undefined
    scoped: string | null
    attachments?: string | null | undefined
    attachments_upload?: string | null | undefined
    attachments_delete?: string | null | undefined
    ai_query?: string | null | undefined
    ai_summarize?: string | null | undefined
    ai_import_assist?: string | null | undefined
    ai_action_propose?: string | null | undefined
    ai_action_items?: string | null | undefined
    ai_batch_edits?: string | null | undefined
    ai_conditional_formatting?: string | null | undefined
    ai_formula?: string | null | undefined
    ai_saved_views?: string | null | undefined
    ai_quick_create?: string | null | undefined
    ai_investigate?: string | null | undefined
    ai_what_if?: string | null | undefined
    ai_impact_preview?: string | null | undefined
    ai_approval_triage?: string | null | undefined
    ai_diagnose?: string | null | undefined
    ai_chart_resolve?: string | null | undefined
    ai_prompts?: string | null | undefined
    ai_prompt_item?: string | null | undefined
    ai_feedback?: string | null | undefined
    ai_route?: string | null | undefined
    ai_compound?: string | null | undefined
    frozen_snapshots?: string | null | undefined
    comments?: string | null | undefined
    comment_mentions?: string | null | undefined
    feeds?: string | null | undefined
    portals?: string | null | undefined
    portal_logout?: string | null | undefined
    hygiene?: string | null | undefined
    hygiene_scan?: string | null | undefined
    hygiene_duplicate_dismiss?: string | null | undefined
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

export interface CellFxMeta {
    converted: number | null
    currency: string
    in_cents: boolean
    native_amount: number | string | null
    native_currency: string
    rate: string | null
    source: string | null
    as_of: string | null
    stale: boolean
    unconvertible: boolean
}

export interface CellMetaEntry {
    tone?: SemanticTone | null | undefined
    tooltip?: string | null | undefined
    comparison?: ComparisonMetricPayload | null | undefined
    fx?: CellFxMeta | null | undefined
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

export interface CellCommentsSummary {
    total: number
    unresolved: number
    resolved: number
    unread: boolean
}

export interface RowCommentsSummary {
    total: number
    unresolved: number
    resolved: number
    unread: boolean
    row_unresolved: number
    cells?: Record<string, CellCommentsSummary> | undefined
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
    _comments?: RowCommentsSummary | null | undefined
    _hygiene?: TableRowHygieneMeta | null | undefined
    cells: TCells
    meta: Record<string, unknown>
}

export interface TableSummaryItem {
    key: string
    label: string
    value: number | string | Record<string, number> | null
    formatted?: string | null | undefined
    scope: 'filtered' | 'page'
    comparison?: SummaryComparisonPayload | null | undefined
    currency?: string | null | undefined
    fx_normalized?: boolean | undefined
    unconvertible_count?: number | undefined
}

export type TableSummaries = Record<string, TableSummaryItem[]>

export interface TableGroupItem {
    key: string
    label: string
    count: number
    subtotals?: Record<string, number | string> | undefined
    summaries?: TableSummaries | undefined
    rows?: TableRow[] | undefined
    comparison?: { count?: ComparisonMetricPayload | null | undefined } | null | undefined
    depth?: number | undefined
    path?: string | undefined
    path_keys?: readonly string[] | undefined
    group_by_key?: string | undefined
    children?: readonly TableGroupItem[] | undefined
}

export type PivotCellRawValue = number | Record<string, number> | null

export interface PivotCellValue {
    value: PivotCellRawValue
    display_value: number | null
    count?: number | undefined
    unconvertible_count?: number | undefined
}

export interface PivotColumnNode {
    key: string
    path: string
    path_keys: readonly string[]
    label: string
    depth: number
    dimension_key: string
    col_span: number
    children?: readonly PivotColumnNode[] | undefined
}

export interface PivotLeafColumn {
    path: string
    path_keys: readonly string[]
    label: string
}

export interface PivotRowNode {
    key: string
    path: string
    path_keys: readonly string[]
    label: string
    depth: number
    dimension_key: string
    row_count: number
    cells: Record<string, Record<string, PivotCellValue>>
    totals?: Record<string, PivotCellValue> | undefined
    children?: readonly PivotRowNode[] | undefined
}

export interface PivotPayload {
    active_rows: readonly string[]
    active_cols: readonly string[]
    active_measures: readonly string[]
    calculation: PivotCalculation
    sort_by: string | null
    sort_dir: 'asc' | 'desc'
    measures: readonly PivotMeasureSchema[]
    column_headers: readonly PivotColumnNode[]
    leaf_columns: readonly PivotLeafColumn[]
    rows: readonly PivotRowNode[]
    column_totals?: Record<string, Record<string, PivotCellValue>> | undefined
    grand_total?: Record<string, PivotCellValue> | undefined
    matched_rows: number
    truncated_rows: boolean
    truncated_columns: boolean
    truncated_cells: boolean
    unsupported_reason?: 'unsupported_datasource' | null | undefined
}

export interface ChartCrossFilterMeta {
    enabled: true
    filter_key: string
    filter_type: 'select' | 'multi_select' | 'boolean' | 'date_range'
    date_bucket?: 'day' | 'week' | 'month' | 'quarter' | 'year' | null | undefined
    multi?: boolean | undefined
    has_transform?: boolean | undefined
}

export interface ChartSeriesCrossFilterMeta {
    enabled: true
    filter_key: string
    filter_type: 'select' | 'multi_select' | 'boolean'
    series_value: string
}

export interface TableChartSeriesMeta {
    cross_filter?: ChartCrossFilterMeta | null | undefined
    series_cross_filter?: ChartSeriesCrossFilterMeta | null | undefined
    fx_normalized?: boolean | undefined
    [key: string]: unknown
}

export interface TableChartPoint {
    key?: string | undefined
    label: string
    value: number
    tone?: SemanticTone | undefined
    formatted?: string | undefined
    currency?: string | undefined
    filter_value?: unknown
}

export interface TableChartSeries {
    key: string
    label: string
    type: 'bar' | 'line' | 'area' | 'donut'
    points?: TableChartPoint[] | undefined
    labels?: readonly string[] | undefined
    values?: readonly number[] | undefined
    tones?: readonly SemanticTone[] | undefined
    meta?: TableChartSeriesMeta | undefined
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
    pivot?: PivotPayload | null | undefined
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
          state: Partial<TableQueryState> & {
              formatting_rules?: ConditionalFormattingRule[] | undefined
          }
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
          currency_code?: string | null | undefined
          prefix?: string | null | undefined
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
          currency_code?: string | null | undefined
          prefix?: string | null | undefined
          suffix?: string | null | undefined
          sql_sortable?: boolean | undefined
      }
    | {
          operation: 'delete_formula_column'
          formula_id: string
      }
    | {
          operation: 'create_comment'
          row_key: string
          column_key?: string | null | undefined
          parent_id?: string | null | undefined
          body: string
          mention_ids?: string[] | undefined
      }
    | {
          operation: 'update_comment'
          row_key: string
          comment_id: string
          body: string
          mention_ids?: string[] | undefined
      }
    | {
          operation: 'delete_comment'
          row_key: string
          comment_id: string
      }
    | {
          operation: 'resolve_comment'
          row_key: string
          comment_id: string
      }
    | {
          operation: 'reopen_comment'
          row_key: string
          comment_id: string
      }
    | {
          operation: 'mark_comments_read'
          row_key: string
      }
    | {
          operation: 'test_row_trigger'
          trigger_key: string
          row_key: string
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

export interface MergeFieldChoicePayload {
    source: 'row' | 'strategy' | 'custom'
    row_key?: string | null | undefined
    value?: unknown
}

export interface MergeRecordsPreviewPayload {
    scope: 'bulk'
    action: string
    keys: string[]
    master_key?: string | null | undefined
    field_choices?: Record<string, MergeFieldChoicePayload> | undefined
    row_versions?: Record<string, string | null> | undefined
}

export interface MergePreviewRecord {
    _key: string
    _version: string | null
    display_label: string
    is_master: boolean
    is_recommended_master: boolean
    lock_holder: RowLockInfo | null
}

export interface MergePreviewFieldValue {
    raw: unknown
    display: string
    is_empty: boolean
}

export interface MergePreviewField {
    key: string
    label: string
    strategy: MergeFieldStrategy
    allow_custom_input: boolean
    has_difference: boolean
    values_by_row: Record<string, MergePreviewFieldValue>
    resolved_value: unknown
    resolved_display: string
    selected_source: 'row' | 'strategy' | 'custom'
    selected_row_key: string | null
    validation_errors: string[]
}

export interface MergePreviewRelationImpact {
    relation: string
    label: string
    count: number
    overlap_count: number
    description: string | null
    counts_by_row: Record<string, number>
}

export interface MergePreviewConflict {
    code: string
    severity: 'blocker' | 'warning'
    message: string
    field: string | null
    row_keys: string[]
}

export interface MergeRecordsPreviewResponse {
    ok: true
    kind: 'record_merge'
    action: string
    merge_token: string
    expires_at: string
    recommended_master_key: string
    master_key: string
    duplicate_keys: string[]
    records: MergePreviewRecord[]
    fields: MergePreviewField[]
    relation_impacts: MergePreviewRelationImpact[]
    disposition: {
        mode: DuplicateDisposition
        summary: string
    }
    conflicts: MergePreviewConflict[]
    locks: Array<{
        row_key: string
        display_label: string
        locked_by: RowLockInfo
    }>
    requires_approval: boolean
    approval_chain: {
        key: string
        stages_count: number
        maker_checker: boolean
    } | null
    danger_confirm: {
        phrase: string
        title: string
        message: string
    } | null
    can_commit: boolean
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
          ai_action_token?: string | undefined
          danger_confirmed?: boolean | undefined
          danger_confirm_phrase?: string | undefined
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
          ai_action_token?: string | undefined
          danger_confirmed?: boolean | undefined
          danger_confirm_phrase?: string | undefined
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
    compare?: ComparisonMode | null | undefined
    compare_start?: string | null | undefined
    compare_end?: string | null | undefined
    view_options?: Record<string, ViewOptionValue> | undefined
    currency?: string | null | undefined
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
    pdf_paper?: PdfPaperSize | undefined
    pdf_orientation?: PdfOrientation | undefined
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
        | 'change_history'
        | 'tabs'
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

export interface ImportSuggestedProfile {
    profile: ImportMappingProfile
    score: number
    matched_headers: string[]
    missing_headers: string[]
    reason: 'explicit' | 'header_fingerprint' | 'default'
}

export interface ImportDryRunBreakdown {
    total: number
    inserts: number
    updates: number
    skips: number
    invalid: number
    computed_at: string
    approximate?: boolean | undefined
}

export interface ImportRepreviewPayload {
    import_token: string
    profile_id?: string | null | undefined
    mapping?: Record<string, string> | undefined
    slot_mappings?: Record<string, string[]> | undefined
    sheet_mappings?: Record<string, string> | undefined
    transforms?: Record<string, ImportTransformRule[]> | undefined
    column_defaults?: Record<string, string | number | boolean | null> | undefined
    match_mode?: ImportMatchMode | undefined
}

export interface ImportProfileSavePayload {
    name: string
    description?: string | null | undefined
    visibility?: 'personal' | 'team' | undefined
    is_default?: boolean | undefined
    mapping: Record<string, string>
    header_aliases?: Record<string, string> | undefined
    slot_mappings?: Record<string, string[]> | undefined
    sheet_mappings?: Record<string, string> | undefined
    transforms?: Record<string, ImportTransformRule[]> | undefined
    column_defaults?: Record<string, string | number | boolean | null> | undefined
    match_mode?: ImportMatchMode | null | undefined
}

export interface ImportProfileListResponse {
    profiles: ImportMappingProfile[]
    can_manage: boolean
    can_share: boolean
}

export interface ImportProfileMutationResponse {
    profile: ImportMappingProfile
    stripped_column_count: number
}

export interface ImportProfileDeleteResponse {
    deleted: boolean
    id: string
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
    active_profile_id?: string | null | undefined
    profile_auto_matched?: boolean | undefined
    profile_match_reason?: 'explicit' | 'header_fingerprint' | 'default' | null | undefined
    profile_match_score?: number | null | undefined
    active_match_mode?: ImportMatchMode | undefined
    active_transforms?: Record<string, ImportTransformRule[]> | undefined
    active_column_defaults?: Record<string, string | number | boolean | null> | undefined
    active_sheet_mappings?: Record<string, string> | undefined
    suggested_profiles?: ImportSuggestedProfile[] | undefined
    dry_run?: ImportDryRunBreakdown | null | undefined
    profile_warnings?: string[] | undefined
}

export interface ImportCommitPayload {
    import_token: string
    mapping: Record<string, string>
    slot_mappings?: Record<string, string[]> | undefined
    skip_invalid_rows: boolean
    profile_id?: string | null | undefined
    match_mode?: ImportMatchMode | undefined
    transforms?: Record<string, ImportTransformRule[]> | undefined
    column_defaults?: Record<string, string | number | boolean | null> | undefined
    sheet_mappings?: Record<string, string> | undefined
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

export interface AiQueryUiStatePayload {
    column_visibility?: Record<string, boolean> | undefined
    column_order?: string[] | undefined
    column_pinning?:
        | {
              left?: string[] | undefined
              right?: string[] | undefined
          }
        | undefined
    density?: TableDensity | undefined
    wrap?: WrapMode | undefined
    column_wrap?: Record<string, WrapMode> | undefined
    column_widths?: Record<string, number> | undefined
}

export interface AiPinnedRowsInput {
    top: string[]
    bottom: string[]
}

export type AiQueryIntent = 'auto' | 'query' | 'export' | 'schedule' | 'alert'

export interface AiConversationTurnWire {
    prompt: string
    applied_explanation: string
    applied_patch: AiQueryPatch
}

export interface AiQueryRequestPayload {
    prompt?: string | undefined
    template_id?: string | undefined
    template_params?: Record<string, string | number | null> | undefined
    state: Partial<TableQueryState>
    merge_mode?: 'merge' | 'replace' | undefined
    ui_state?: AiQueryUiStatePayload | undefined
    /**
     * Sent ONLY when schema.capabilities.ai_pin_rows === true and top.length + bottom.length > 0.
     * Client caps each array at 50 entries; Laravel validates max:50 items, each string max:128.
     * Used ONLY on PHP server for live unpin resolution and current_pin indicators; NEVER sent to LLM drivers.
     */
    pinned_rows?: AiPinnedRowsInput | undefined
    intent?: AiQueryIntent | undefined
    history?: AiConversationTurnWire[] | undefined
    response_locale?: string | null | undefined
    linked_tables?: string[] | undefined
}

export interface AiUiPatch {
    show_columns?: string[] | undefined
    hide_columns?: string[] | undefined
    visible_columns?: string[] | undefined
    column_set?: string | null | undefined
    column_order?: string[] | undefined
    move_columns_first?: string[] | undefined
    move_columns_last?: string[] | undefined
    pin_left?: string[] | undefined
    pin_right?: string[] | undefined
    unpin_columns?: string[] | undefined
    density?: TableDensity | null | undefined
    wrap?: WrapMode | null | undefined
    column_wrap?: Record<string, WrapMode> | null | undefined
    column_widths?: Record<string, number> | undefined
    reset_layout?: boolean | undefined
}

export interface AiPrefillChip {
    key: string
    label: string
    value_label: string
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
    | 'per_page'
    | 'view_option'
    | 'columns_visible'
    | 'columns_order'
    | 'columns_pinned'
    | 'columns_widths'
    | 'hide_column'
    | 'show_column'
    | 'visible_columns'
    | 'column_set'
    | 'reset_layout'
    | 'column_order'
    | 'move_columns_first'
    | 'move_columns_last'
    | 'pin_left'
    | 'pin_right'
    | 'unpin_column'
    | 'density'
    | 'wrap'
    | 'column_wrap'
    | 'chart'
    | 'formatting_rules'
    | 'formatting_rule'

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
    type: AiProposedChipType
    key: string
    label: string
    value_label: string
    meta?: AiProposedChipMeta | undefined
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

export type AiProposalOutcome = 'applied' | 'undone' | 'discarded'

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

export interface AiRowPinSummaryCell {
    key: string
    label: string
    value: string
}

export interface AiRowPinPreviewRow<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    key: string
    primary_label: string
    summary_cells: AiRowPinSummaryCell[]
    current_pin: 'top' | 'bottom' | null
    row?: TableRow<TCells> | null | undefined
}

export interface AiRowPinRuleSummary {
    unpin: boolean
    unpin_all: boolean
    position: 'top' | 'bottom' | null
    limit: number
    requested_limit: number
    clamped: boolean
    rule_chips: AiProposedChip[]
}

export interface AiRowPinProposalPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: 'pin' | 'unpin'
    position: 'top' | 'bottom' | null
    rule: AiRowPinRuleSummary
    rows: AiRowPinPreviewRow<TCells>[]
    matched_count: number
    has_more_matches: boolean
    max_rows: number
}

export interface AiCompareRuleChip {
    type:
        | 'filter'
        | 'sort'
        | 'search'
        | 'search_terms'
        | 'tab'
        | 'preset'
        | 'date_window'
        | 'limit'
        | 'differences_only'
        | 'focus_columns'
        | (string & {})
    key: string
    label: string
    value_label: string
}

export interface AiCompareRowsRulePayload {
    filter_state: Record<string, FilterValue>
    search: string | null
    search_terms: string[]
    sort: SortClause[]
    tab: string | null
    filter_presets: string[]
    date_start: string | null
    date_end: string | null
    date_period: DatePeriod | null
    limit: number
    requested_limit: number
    min_rows: number
    max_rows: number
    clamped: boolean
    highlight_differences_only: boolean
    focus_columns: string[]
    rule_chips: AiCompareRuleChip[]
}

export interface AiCompareRowsSummaryCell {
    key: string
    label: string
    value: string
}

export interface AiCompareRowsPreviewRow<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    key: string
    primary_label: string
    summary_cells: AiCompareRowsSummaryCell[]
    row: TableRow<TCells>
    matched_term?: string | null | undefined
}

export interface AiCompareRowsProposalPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    status: 'ready' | 'insufficient_rows'
    rule: AiCompareRowsRulePayload
    rows: AiCompareRowsPreviewRow<TCells>[]
    matched_count: number
    has_more_matches: boolean
    compare_columns?: string[] | null | undefined
    resolution_notes: string[]
    error?: string | null | undefined
}
export type AiClarificationStateOverride = Omit<Partial<TableQueryState>, 'search'> & {
    search?: string | null | undefined
}

export interface AiClarificationOption {
    id: string
    label: string
    prompt_patch?: string | null | undefined
    state_override?: AiClarificationStateOverride | null | undefined
}

export interface AiClarificationPrompt {
    id: string
    question: string
    options: AiClarificationOption[]
}

export interface AiQueryProposalResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    proposal_id: string
    schema_hash: string
    patch: AiQueryPatch
    ui_patch?: AiUiPatch | null | undefined
    chart_proposal?: AiChartProposalSpec | null | undefined
    chart_preview?: AiChartPreviewPayload | null | undefined
    validated_state: TableQueryState
    applied_chips: AiProposedChip[]
    row_pinning?: AiRowPinProposalPayload<TCells> | null | undefined
    compare_rows?: AiCompareRowsProposalPayload<TCells> | null | undefined
    row_drill_down?: AiRowDrillDownProposalPayload<TCells> | null | undefined
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_fields: string[]
    cached: boolean
    /** Present ONLY in JSON when a validated workflow pre-fill was proposed; omitted otherwise. */
    prefill?: AiWorkflowPrefill | null | undefined
    impact_preview?: AiProposalImpactPreview | null | undefined
    response_locale?: string | null | undefined
    response_dir?: 'ltr' | 'rtl' | null | undefined
    /** Present ONLY when clarification chips are enabled and the proposal is ambiguous/low-confidence. */
    clarifications?: AiClarificationPrompt[] | null | undefined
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
    response_locale?: string | null | undefined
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
    formatting_rules?: ConditionalFormattingRule[] | undefined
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
    formatting_rules?: ConditionalFormattingRule[] | undefined
    formatting_merge_mode?: 'merge' | 'replace' | undefined
    formatting_chips?: AiProposedChip[] | undefined
    formatting_dropped_rules?: AiFormattingDroppedRule[] | undefined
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

export interface AiActionSkippedReason {
    code: 'unauthorized' | 'ineligible' | 'not_selectable' | 'cohort_excluded' | 'row_locked' | 'dry_run_skip'
    label: string
    count: number
}

export interface AiActionImpactItem {
    key: string
    label: string
    value: unknown
    format: 'number' | 'money' | 'text' | 'percent'
    currency?: string | undefined
    in_cents?: boolean | undefined
    tone?: 'neutral' | 'info' | 'warning' | 'danger' | undefined
}

export interface AiActionBlockerItem {
    code: string
    message: string
}

export interface AiActionWarningItem {
    code: string
    message: string
}

export interface AiActionAffectedColumn {
    key: string
    label: string
}

export interface AiActionAffectedRow {
    _key: string
    cells: Record<string, unknown>
}

export interface AiActionAffectedItemsMeta {
    page: number
    per_page: number
    total: number
    last_page: number
    search: string
    has_more: boolean
}

export interface AiActionAffectedItemsPage {
    columns: readonly AiActionAffectedColumn[]
    rows: readonly AiActionAffectedRow[]
    meta: AiActionAffectedItemsMeta
}

export interface AiActionProposeRequestPayload {
    prompt: string
    state?: Record<string, unknown> | undefined
    context_row_key?: string | null | undefined
    selection?: {
        keys?: readonly string[] | undefined
        excluded_keys?: readonly string[] | undefined
        select_all_matching?: boolean | undefined
    } | undefined
    page?: number | undefined
    per_page?: number | undefined
}

export interface AiActionItemsRequestPayload {
    ai_action_token: string
    page?: number | undefined
    per_page?: number | undefined
    search?: string | undefined
    refresh?: boolean | undefined
    input?: Record<string, unknown> | undefined
    excluded_keys?: readonly string[] | undefined
    selected_row_key?: string | null | undefined
}

export interface AiActionItemsResponse {
    affected_items: AiActionAffectedItemsPage
    ai_action_token?: string | undefined
    impact_token?: string | null | undefined
    expires_at?: string | undefined
    state_hash?: string | undefined
    eligible_count?: number | undefined
    skipped_count?: number | undefined
    skipped_reasons?: readonly AiActionSkippedReason[] | undefined
    impacts?: readonly AiActionImpactItem[] | undefined
    warnings?: readonly AiActionWarningItem[] | undefined
    blockers?: readonly AiActionBlockerItem[] | undefined
    input_errors?: Record<string, string[]> | undefined
    can_execute?: boolean | undefined
    will_queue?: boolean | undefined
    excluded_keys?: readonly string[] | undefined
    selected_row_valid?: boolean | undefined
}

export interface AiActionProposalResponse {
    proposal_id: string
    action_key: string
    action_label: string
    action_description: string | null
    action_variant: ActionVariant
    scope: 'row' | 'bulk'
    is_bulk_edit: boolean
    fields: readonly ActionFieldSchema[]
    confirm: ActionConfirmConfig | null
    target_mode: 'query' | 'current_selection' | 'context_row'
    selection_mode: 'matching' | 'keys' | 'single_row'
    explanation: string
    confidence: number
    ambiguities: readonly string[]
    dropped_fields: readonly string[]
    input_values: Record<string, unknown>
    checked_fields: readonly string[]
    input_errors: Record<string, string[]>
    has_input_dependent_rules: boolean
    requires_danger_ack: boolean
    danger_confirm_phrase: string | null
    requires_row_choice: boolean
    can_execute: boolean
    will_queue: boolean
    eligible_count: number
    skipped_count: number
    skipped_reasons: readonly AiActionSkippedReason[]
    impacts: readonly AiActionImpactItem[]
    warnings: readonly AiActionWarningItem[]
    blockers: readonly AiActionBlockerItem[]
    affected_items: AiActionAffectedItemsPage
    ai_action_token: string
    impact_token: string | null
    expires_at: string
    state_hash: string
}

export interface AiBatchEditRequestPayload {
    prompt: string
    state: NonPaginatedTableQueryState
    selected_row_keys?: string[] | undefined
}

export interface AiStagedCellDraft {
    row_key: string
    row_label: string
    column: string
    column_label: string
    interaction: 'update' | 'toggle'
    current_value: unknown
    proposed_value: unknown
    current_display: string
    proposed_display: string
    _version: string | null
    requires_confirm?: boolean | undefined
}

export interface AiBatchEditDroppedEdit {
    column_key: string
    reason: 'column_not_editable' | 'invalid_interaction' | 'duplicate'
}

export interface AiBatchEditValidationSkippedItem {
    row_key: string
    row_label: string
    column: string
    column_label: string
    messages: string[]
}

export interface AiBatchEditSkippedSummary {
    unauthorized_count: number
    locked_count: number
    validation_failed_count: number
    unchanged_count: number
}

export interface AiBatchEditStagingResponse {
    proposal_id: string
    schema_hash: string
    target_scope: 'query' | 'current_view' | 'selected'
    target_query_patch: AiQueryPatch | null
    target_chips: AiProposedChip[]
    drafts: AiStagedCellDraft[]
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_edits: AiBatchEditDroppedEdit[]
    dropped_fields: string[]
    skipped_summary: AiBatchEditSkippedSummary
    validation_skipped: AiBatchEditValidationSkippedItem[]
    total_matching_rows: number
    affected_row_count: number
    truncated: boolean
    capped_at: number
}

export interface AiFormattingRequestPayload {
    prompt: string
    merge_mode?: 'merge' | 'replace' | undefined
    existing_rules?: readonly ConditionalFormattingRule[] | undefined
    state?: Partial<TableQueryState> | undefined
    include_impact_preview?: boolean | undefined
}

export interface AiFormattingDroppedRule {
    index: number
    name?: string | null | undefined
    reason:
        | 'disallowed_field'
        | 'invalid_operator'
        | 'disallowed_style'
        | 'depth_or_limit_exceeded'
        | 'capacity_exceeded'
        | 'invalid_structure'
        | 'invalid_rule'
}

export interface AiFormattingProposalResponse {
    proposal_id: string
    schema_hash: string
    merge_mode: 'merge' | 'replace'
    proposed_rules: ConditionalFormattingRule[]
    explanation: string
    confidence: number
    ambiguities: string[]
    dropped_rules: AiFormattingDroppedRule[]
    cached: boolean
    impact_preview?: AiProposalImpactPreview | null | undefined
    transient?: boolean | undefined
    max_transient_rules?: number | undefined
}

export type AiImpactPreviewKind =
    | 'query'
    | 'conditional_formatting'
    | 'batch_edits'
    | 'action'

export type AiImpactPreviewStatus = 'ready' | 'redacted' | 'timeout' | 'unavailable'

export type AiImpactPreviewUnavailableReason =
    | 'sensitive_predicate'
    | 'timeout'
    | 'capability_disabled'
    | 'data_source_unsupported'
    | 'count_failed'

export interface AiImpactPreviewPerRuleCount {
    key: string
    label: string
    matched: number
    total: number
}

export interface AiImpactPreviewAffectedColumn {
    key: string
    label: string
    kind: 'filter' | 'group' | 'column' | 'field'
    changed: boolean
}

/** Additive, opt-in preview of what an AI proposal will match before Apply. */
export interface AiProposalImpactPreview {
    kind: AiImpactPreviewKind
    status: AiImpactPreviewStatus
    matched_count: number | null
    total_count: number | null
    delta_vs_current: number | null
    per_rule_counts: AiImpactPreviewPerRuleCount[]
    affected_column_summary: AiImpactPreviewAffectedColumn[]
    truncated: boolean
    unavailable_reason: AiImpactPreviewUnavailableReason | null
    computed_at: string
    cached: boolean
}

export interface AiImpactPreviewRequestPayload {
    kind: 'conditional_formatting'
    state?: Partial<TableQueryState> | undefined
    rules: readonly ConditionalFormattingRule[]
}

export interface AiImpactPreviewResponse {
    impact_preview: AiProposalImpactPreview
}

export type AiCompoundSectionKey = 'query' | 'formatting' | 'saved_view'

export type AiCompoundAvailableSectionKey = AiCompoundSectionKey | 'chart'

export type AiCompoundSkipReason =
    | 'not_enabled'
    | 'not_authorized'
    | 'empty'
    | 'driver_unavailable'
    | 'validation_failed'
    | 'capacity_exceeded'

export interface AiCompoundRequestPayload extends Omit<AiQueryRequestPayload, 'ui_state'> {
    ui_state?:
        | (AiQueryUiStatePayload & {
              columns?: SavedViewStateSchema['columns'] | undefined
          })
        | undefined
    sections?: AiCompoundSectionKey[] | undefined
    formatting_merge_mode?: 'merge' | 'replace' | undefined
    active_view_id?: string | null | undefined
    client_views?: AiSavedViewClientViewSummary[] | undefined
}

export interface AiCompoundProposalResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    proposal_id: string
    schema_hash: string
    available_sections: AiCompoundAvailableSectionKey[]
    skipped_sections: { key: AiCompoundSectionKey; reason: AiCompoundSkipReason }[]
    sections: {
        query: AiQueryProposalResponse<TCells> | null
        formatting: AiFormattingProposalResponse | null
        saved_view: AiSavedViewProposalResponse | null
    }
    explanation: string
    confidence: number
    warnings: string[]
    dropped_fields: string[]
    cached: boolean
}

export interface AiFormulaExistingDraft {
    label?: string | null | undefined
    expression?: string | null | undefined
    format?: FormulaOutputFormat | null | undefined
    decimals?: number | null | undefined
    currency_code?: string | null | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    sql_sortable?: boolean | undefined
}

export interface AiFormulaRequestPayload {
    prompt: string
    state?: Partial<TableQueryState> | undefined
    existing_formula?: AiFormulaExistingDraft | null | undefined
}

export interface AiFormulaPreviewRow {
    row_key: string
    inputs: Record<string, string | number | boolean | null>
    value: string | number | boolean | null
    formatted: string | null
}

export interface AiFormulaProposalResponse {
    proposal_id: string
    label: string
    expression: string
    format: FormulaOutputFormat
    decimals: number | null
    currency_code: string | null
    prefix: string | null
    suffix: string | null
    sql_sortable: boolean
    sql_compilable: boolean
    sql_non_compilable_reason: string | null
    referenced_columns: string[]
    explanation: string
    confidence: number
    ambiguities: string[]
    warnings: string[]
    preview_rows: AiFormulaPreviewRow[]
    cached: boolean
    schema_hash: string
}

export type FormulaSaveSetPayload = Extract<
    SetOperationPayload,
    { operation: 'save_formula_column' | 'update_formula_column' }
>

export type SaveFormulaProposalInput =
    | FormulaSaveSetPayload
    | (Omit<Extract<SetOperationPayload, { operation: 'save_formula_column' }>, 'operation'> & {
          operation?: undefined
      })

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

export interface BreakGlassRevealRequestPayload {
    row_key: string
    column: string
    reason_code?: string | null | undefined
    reason_note?: string | null | undefined
}

export interface BreakGlassQuotaStatus {
    limit: number | null
    remaining: number | null
    reset_at: string | null
    scope: string
}

export interface BreakGlassRevealResponse {
    ok: true
    audit_id: string
    column: string
    row_key: string
    value: string | null
    ttl_seconds: number
    expires_at: string
    allow_copy: boolean
    quota: BreakGlassQuotaStatus | null
}

export interface BreakGlassAuditCopyRequestPayload {
    row_key: string
    column: string
    audit_id: string
}

export interface TabulaErrorPayload {
    message?: string | undefined
    error?: string | undefined
    code?: string | null | undefined
    error_code?: string | null | undefined
    provider?: string | null | undefined
    model?: string | null | undefined
    reason?: string | null | undefined
    detail?: string | null | undefined
    retry_after?: number | undefined
    scope?: AiTokenBudgetScope | (string & {}) | null | undefined
    reset_at?: string | null | undefined
    locked_until?: string | null | undefined
    is_permanently_locked?: boolean | undefined
    integrity_status?: FrozenSnapshotIntegrityStatus | string | null | undefined
    reauth_url?: string | null | undefined
    limit?: number | null | undefined
    remaining?: number | null | undefined
    errors?: Record<string, string[]> | undefined
    formula_diagnostic?: FormulaDiagnosticSchema | undefined
    row?: TableRow | undefined
    conflicts?: BatchVersionConflictItem[] | undefined
    expected_count?: number | undefined
    actual_count?: number | undefined
    matched_count?: number | undefined
    min_rows?: number | undefined
    quota?: ExportQuotaExceededDetail | { used: number; max: number } | undefined
    drift_reason?:
        | 'count_changed'
        | 'state_changed'
        | 'selection_changed'
        | 'preview_expired'
        | 'input_changed'
        | (string & {})
        | undefined
    preview_required?: boolean | undefined
    refresh_required?: boolean | undefined
    locked_by?: RowLockInfo | null | undefined
    conflict_keys?: string[] | undefined
    rows?: TableRow[] | undefined
    locks?: MergeRecordsPreviewResponse['locks'] | undefined
    ambiguities?: string[] | undefined
    dropped_fields?: string[] | undefined
    missing_pairs?: readonly string[] | undefined
}

export type AiRoutedCapabilityToken =
    | 'query'
    | 'conditional_formatting'
    | 'action'
    | 'batch_edits'
    | 'formula'
    | 'saved_view'
    | 'quick_create'
    | 'summarize'
    | 'investigate'
    | 'approval_triage'
    | 'diagnose'
    | 'what_if'

export type AiIntentRouteDispatch = 'client' | 'server'

export type AiIntentRouteDegraded =
    | 'no_match'
    | 'budget'
    | 'driver_unavailable'
    | 'invalid_driver_output'

export interface AiIntentRoutePayload {
    prompt: string
    state?: Partial<TableQueryState> | undefined
    ui_state?: Record<string, unknown> | undefined
    merge_mode?: 'merge' | 'replace' | undefined
    existing_rules?: readonly ConditionalFormattingRule[] | undefined
    selected_row_keys?: readonly string[] | undefined
    context_row_key?: string | null | undefined
    diagnostics?: Record<string, unknown> | undefined
    force_refresh?: boolean | undefined
    active_view_id?: string | null | undefined
    current_views?: readonly AiSavedViewClientViewSummary[] | undefined
    history?: readonly AiConversationTurnWire[] | undefined
}

export interface AiIntentRouteWire {
    route_id: string
    capabilities: readonly AiRoutedCapabilityToken[]
    alternatives: readonly AiRoutedCapabilityToken[]
    excluded: readonly { capability: string; reason: string }[]
    primary: AiRoutedCapabilityToken
    confidence: number
    reason: string
    routed_by: 'driver' | 'keyword' | 'fallback'
    dispatch: AiIntentRouteDispatch
    degraded: AiIntentRouteDegraded | null
    schema_hash: string
    cached: boolean
}

export interface AiRoutedPartialFailure {
    capability: string
    status: number
    code: string
    message: string
}

export interface AiRoutedProposalResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    route: AiIntentRouteWire
    dispatch: AiIntentRouteDispatch
    proposals: {
        query?: AiQueryProposalResponse<TCells>
        conditional_formatting?: AiFormattingProposalResponse
        action?: AiActionProposalResponse
        batch_edits?: AiBatchEditStagingResponse
        formula?: AiFormulaProposalResponse
        saved_view?: AiSavedViewProposalResponse
        quick_create?: AiQuickCreateProposalResponse
        summarize?: AiSummaryResponse
        investigate?: AiOutlierInvestigationResponse
        approval_triage?: AiApprovalTriageResponse
        diagnose?: AiDiagnosticResponse
        what_if?: AiWhatIfSimulationResponse
    }
    partial_failures: readonly AiRoutedPartialFailure[]
}

export type ChangeHistoryEventType =
    | 'created'
    | 'inline_edit'
    | 'batch_edit'
    | 'action'
    | 'bulk_action'
    | 'approval'
    | 'revert_field'
    | 'restore_snapshot'
    | 'eloquent_created'
    | 'eloquent_updated'
    | 'eloquent_restored'
    | 'external'
    | (string & {})

export interface ChangeHistoryActorPayload {
    id: string | null
    label: string
}

export interface ChangeHistoryFieldDiffPayload {
    field: string
    label: string
    old_value: unknown
    new_value: unknown
    old_display: string | null
    new_display: string | null
    redacted: boolean
    redacted_label: string | null
    revertible: boolean
}

export interface ChangeHistoryApprovalLinkPayload {
    request_id: string
    chain_key: string | null
    status?: 'pending' | 'approved' | 'rejected' | 'cancelled' | null | undefined
    external_reference_url?: string | null | undefined
}

export interface ChangeHistoryEntryPayload {
    id: string
    event: ChangeHistoryEventType
    occurred_at: string
    actor: ChangeHistoryActorPayload
    ip_address?: string | null | undefined
    user_agent?: string | null | undefined
    reason?: string | null | undefined
    ticket_id?: string | null | undefined
    batch_id?: string | null | undefined
    reverted_from_entry_id?: string | null | undefined
    approval?: ChangeHistoryApprovalLinkPayload | null | undefined
    changes: ChangeHistoryFieldDiffPayload[]
    can_restore_snapshot: boolean
}

export interface ChangeHistoryListResponse {
    row_key: string
    version: string | null
    heading: string | null
    entries: ChangeHistoryEntryPayload[]
    next_cursor: string | null
    has_more: boolean
    available_actors: Array<{ id: string; label: string }>
    available_events: ChangeHistoryEventType[]
    permissions: {
        can_revert_field: boolean
        can_restore_version: boolean
    }
}

export interface PointInTimeFieldComparison {
    field: string
    label: string
    snapshot_value: unknown
    snapshot_display: string | null
    compare_value: unknown
    compare_display: string | null
    changed: boolean
    redacted: boolean
    redacted_label: string | null
    revertible: boolean
    reconstructed: boolean
}

export interface ChangeHistorySnapshotResponse {
    row_key: string
    version: string | null
    target_entry_id: string
    target_occurred_at: string
    compare_entry_id: string | null
    compare_occurred_at: string
    truncated: boolean
    walked_entries: number
    can_restore_snapshot: boolean
    fields: PointInTimeFieldComparison[]
}

export interface ChangeHistoryRevertRequestPayload {
    entry_id: string
    mode: 'field' | 'snapshot'
    field?: string | undefined
    target?: 'before' | 'after' | undefined
    fields?: string[] | undefined
    version: string | null
    reason?: string | null | undefined
    ticket_id?: string | null | undefined
}

export interface ChangeHistoryRevertResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    status: 'reverted' | 'pending_approval'
    message: string
    row?: TableRow<TCells> | null | undefined
    entry?: ChangeHistoryEntryPayload | null | undefined
    approval_request_id?: string | null | undefined
    approval_chain_key?: string | null | undefined
}

export interface ChangeHistorySectionData {
    per_page: number
    show_point_in_time_diff: boolean
    lazy: boolean
}

export type FrozenSnapshotStatus =
    | 'pending'
    | 'capturing'
    | 'ready'
    | 'partially_signed'
    | 'signed_off'
    | 'failed'

export type FrozenSnapshotIntegrityStatus = 'verified' | 'tampered' | 'unverifiable'

export interface FrozenSnapshotIntegrity {
    status: FrozenSnapshotIntegrityStatus
    checked_at: string
    reason: string | null
}

export interface FrozenSnapshotSignOffItem {
    id: string
    signer_name: string
    sign_off_role: string | null
    attestation_note: string | null
    signed_at: string
}

export interface FrozenSnapshotSummary {
    id: string
    table_name: string
    period_label: string
    description: string | null
    status: FrozenSnapshotStatus
    frozen_at: string
    row_count: number
    blob_size_bytes: number
    compression: 'gzip' | 'none'
    masked_mode: 'redacted' | 'omit' | 'unmasked'
    content_hash: string | null
    signing_key_id: string | null
    signature_fingerprint: string | null
    created_by_name: string | null
    required_sign_offs: number
    sign_offs: readonly FrozenSnapshotSignOffItem[]
    signed_off_at: string | null
    is_permanently_locked: boolean
    locked_until: string | null
    is_locked: boolean
    can_sign_off: boolean
    can_delete: boolean
    error_message?: string | null | undefined
    query_state?: Partial<TableQueryState> | undefined
}

export interface FrozenSnapshotListResponse {
    data: FrozenSnapshotSummary[]
    meta: {
        current_page: number
        per_page: number
        total: number
        last_page: number
    }
}

export interface FrozenSnapshotCaptureSyncResponse {
    snapshot: FrozenSnapshotSummary
    integrity: FrozenSnapshotIntegrity
}

export interface FrozenSnapshotCaptureQueuedResponse {
    snapshot_id: string
    status: 'pending' | 'capturing'
    status_url: string
    poll_interval_ms: number
}

export interface FrozenSnapshotStatusResponse {
    snapshot_id: string
    status: FrozenSnapshotStatus
    row_count: number
    error_message: string | null
    snapshot: FrozenSnapshotSummary | null
}

export interface FrozenSnapshotSignOffResponse {
    snapshot: FrozenSnapshotSummary
    integrity: FrozenSnapshotIntegrity
}

export interface FrozenSnapshotDeleteResponse {
    deleted: boolean
    id: string
}

export interface FrozenSnapshotViewColumn {
    key: string
    label: string
    component: string
    align: ColumnAlignment
    sortable: boolean
    masked: boolean
}

export interface FrozenSnapshotViewPayload<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    contract_version: number
    frozen_snapshot: FrozenSnapshotSummary
    integrity: FrozenSnapshotIntegrity
    read_only: true
    columns: readonly FrozenSnapshotViewColumn[]
    data: TableRow<TCells>[]
    summaries: TableSummaries
    meta: OffsetPaginationMeta
}

export interface FrozenSnapshotDiffChange {
    type: 'added' | 'removed' | 'modified'
    row_ref: string | null
    row_fp: string
    frozen_cells: Record<string, unknown> | null
    live_cells: Record<string, unknown> | null
    changed_columns: ReadonlyArray<{
        column: string
        frozen: unknown
        live: unknown
    }>
}

export interface FrozenSnapshotDiffResponse {
    snapshot_id: string
    integrity: FrozenSnapshotIntegrity
    frozen_row_count: number
    live_row_count: number
    added_count: number
    removed_count: number
    modified_count: number
    unchanged_count: number
    summary_deltas: Record<
        string,
        ReadonlyArray<{
            key: string
            label: string
            frozen: number | string | null
            live: number | string | null
            delta: number | null
            delta_percent?: number | null | undefined
        }>
    >
    changes: readonly FrozenSnapshotDiffChange[]
    meta: OffsetPaginationMeta
}

export interface CommentAuthor {
    id: string
    label: string
    handle: string | null
    avatar_url: string | null
}

export interface CommentMentionItem {
    actor_id: string
    handle: string
    label: string
}

export interface CommentItem {
    id: string
    column_key: string | null
    column_label: string | null
    parent_id: string | null
    author: CommentAuthor
    body: string
    mentions: readonly CommentMentionItem[]
    is_resolved: boolean
    resolved_at: string | null
    resolved_by: { id: string; label: string } | null
    edited_at: string | null
    created_at: string
    can_edit: boolean
    can_delete: boolean
    can_resolve: boolean
    replies: readonly CommentItem[]
}

export interface MentionCandidateItem {
    id: string
    label: string
    handle: string
    avatar_url: string | null
    subtitle: string | null
}

export interface CommentThreadsResponse {
    row_key: string
    threads: readonly CommentItem[]
    next_cursor: string | null
    has_more: boolean
    row_summary: RowCommentsSummary | null
}

export interface MentionCandidatesResponse {
    candidates: readonly MentionCandidateItem[]
}

export interface CommentMutationResponse {
    comment: CommentItem
    row_summary: RowCommentsSummary | null
}

export interface DeleteCommentResponse {
    deleted_id: string
    deleted_count: number
    row_summary: RowCommentsSummary | null
}

export interface MarkCommentsReadResponse {
    row_summary: RowCommentsSummary | null
}

export type AttachmentPreviewKind =
    | 'image'
    | 'pdf'
    | 'video'
    | 'audio'
    | 'text'
    | 'office'
    | 'archive'
    | 'generic'

export type AttachmentScanStatus = 'clean' | 'pending' | 'quarantined' | 'failed'

export interface AttachmentItem {
    id: string
    name: string
    extension: string | null
    mime_type: string
    size_bytes: number
    preview_kind: AttachmentPreviewKind
    thumbnail_url: string | null
    preview_url?: string | null | undefined
    download_url?: string | null | undefined
    scan_status: AttachmentScanStatus
    can_preview: boolean
    can_download: boolean
    can_delete: boolean
    uploaded_at: string | null
    meta?: Record<string, unknown> | undefined
}

export interface AttachmentCellValue {
    count: number
    can_upload: boolean
    can_delete: boolean
    items: AttachmentItem[]
}

export interface AttachmentListResponse {
    row_key: string
    column: string
    can_upload: boolean
    can_delete: boolean
    items: AttachmentItem[]
}

export interface AttachmentUploadResponse {
    ok: true
    row_key: string
    column: string
    uploaded: AttachmentItem[]
    cell_value: AttachmentCellValue
}

export interface AttachmentDeleteResponse {
    ok: true
    deleted_id: string
    row_key: string
    column: string
    cell_value: AttachmentCellValue
}

export type FeedStatus = 'active' | 'expired' | 'revoked'

export interface FeedSubscriptionItem {
    id: string
    name: string
    format: FeedFormat
    token_prefix: string
    columns: readonly string[]
    expires_at: string
    revoked_at: string | null
    last_accessed_at: string | null
    access_count: number
    created_at: string
    status: FeedStatus
}

export interface FeedListResponse {
    feeds: readonly FeedSubscriptionItem[]
}

export interface FeedCreateQueryPayload {
    filters?: Record<string, FilterValue> | undefined
    search?: string | undefined
    sort?: SortClause[] | undefined
    tab?: string | null | undefined
    timezone?: string | undefined
}

export interface FeedCreatePayload {
    name: string
    format: FeedFormat
    ttl_days?: number | undefined
    columns?: readonly string[] | undefined
    query?: FeedCreateQueryPayload | undefined
}

export interface FeedCreateResponse {
    feed: FeedSubscriptionItem
    feed_url: string
    webcal_url?: string | undefined
}

export interface FeedRevokeResponse {
    ok: true
    id: string
    revoked_at: string
}

export interface PortalOtpChallengeMeta {
    grant_id: string
    label: string
    masked_email: string
    expires_at: string
    otp_ttl_seconds: number
    resend_cooldown_seconds: number
}

export interface PortalBootstrapOtpRequiredResponse {
    mode: 'otp_required'
    portal: PortalOtpChallengeMeta
    endpoints: {
        otp_request: string
        otp_verify: string
    }
}

export interface PortalSessionMeta {
    grant_id: string
    label: string
    scope_summary: string | null
    expires_at: string
    session_expires_at: string
    require_otp: boolean
    csrf_token: string
    logout_url: string
}

export interface PortalBootstrapReadyResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
> {
    mode: 'ready'
    portal: PortalSessionMeta
    table: TableInitialPayload<TCells, TRow>
}

export type PortalBootstrapResponse<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
> = PortalBootstrapOtpRequiredResponse | PortalBootstrapReadyResponse<TCells, TRow>

export interface PortalOtpRequestResponse {
    ok: boolean
    masked_email?: string | undefined
    expires_at?: string | undefined
    otp_ttl_seconds?: number | undefined
    resend_cooldown_seconds?: number | undefined
    retry_after?: number | undefined
    message?: string | null | undefined
}

export interface PortalOtpVerifyPayload {
    code: string
}

export interface PortalOtpVerifyResponse {
    ok: true
    csrf_token: string
    session_expires_at: string
}

export type PortalGrantStatus = 'active' | 'expired' | 'revoked'

export interface PortalGrantSummary {
    id: string
    label: string
    recipient_email: string | null
    token_prefix: string
    scope_values: Record<string, unknown>
    allowed_columns: readonly string[]
    allowed_editable_columns: readonly string[]
    allowed_actions: readonly string[]
    allow_attachments_view: boolean
    allow_attachments_upload: boolean
    allow_attachments_delete: boolean
    allow_comments_view: boolean
    allow_comments_create: boolean
    allow_exports: boolean
    allowed_export_formats: readonly string[]
    require_otp: boolean
    max_uses: number | null
    use_count: number
    expires_at: string
    revoked_at: string | null
    last_accessed_at: string | null
    created_at: string
    status: PortalGrantStatus
}

export interface PortalGrantCreatePayload {
    label: string
    recipient_email?: string | null | undefined
    scope_values: Record<string, unknown>
    allowed_columns?: readonly string[] | undefined
    allowed_editable_columns?: readonly string[] | undefined
    allowed_actions?: readonly string[] | undefined
    allow_attachments_view?: boolean | undefined
    allow_attachments_upload?: boolean | undefined
    allow_attachments_delete?: boolean | undefined
    allow_comments_view?: boolean | undefined
    allow_comments_create?: boolean | undefined
    allow_exports?: boolean | undefined
    allowed_export_formats?: readonly string[] | undefined
    require_otp?: boolean | undefined
    ttl_days?: number | undefined
    max_uses?: number | null | undefined
}

export interface PortalGrantCreateResponse {
    portal: PortalGrantSummary
    portal_url: string
}

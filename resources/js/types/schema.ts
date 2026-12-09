import type { FilterValue, SortClause } from './state'
import type { ScheduledReportsSchema, TableAlertsSchema } from './automations'

export type PaginationMode = 'offset' | 'simple' | 'cursor' | 'load_more' | 'none'

export type CountStrategy = 'exact' | 'estimated' | 'capped' | 'cached'

export type TransportMode = 'tanstack-query' | 'inertia' | 'fetch'

export type TableDensity = 'compact' | 'comfortable' | 'spacious'

export type ColumnAlignment = 'left' | 'center' | 'right'

export type NullsPosition = 'first' | 'last'

export type PinPosition = 'left' | 'right'

export type WrapMode = 'truncate' | 'wrap' | 'nowrap'

export type DatePeriod = 'day' | 'week' | 'month' | 'quarter'

export type FilterLayout = 'toolbar' | 'popover' | 'header_row' | 'sidebar'

export type ActionVariant = 'default' | 'primary' | 'secondary' | 'danger'

export type ActionResultStatus = 'success' | 'info' | 'warning' | 'error'

export type SemanticTone = 'neutral' | 'info' | 'success' | 'warning' | 'danger' | 'muted'

export type RouteDispatch = 'inertia' | 'fetch' | 'browser' | 'download'

export type FilterType =
    | 'select'
    | 'multi_select'
    | 'boolean'
    | 'date_range'
    | 'number_range'
    | 'trashed'
    | 'has_relation'
    | 'query_builder'
    | 'callback'
    | (string & {})

export interface TableCapabilities {
    search: boolean
    multi_sort: boolean
    max_sort_columns: number
    column_visibility: boolean
    column_ordering: boolean
    column_pinning: boolean
    column_resizing: boolean
    density_toggle: boolean
    keyboard_navigation: boolean
    row_expanding: boolean
    row_selection: boolean
    select_all_matching: boolean
    selection_summaries: boolean
    saved_views: boolean
    shared_views: boolean
    component_interactions: boolean
    precognition: boolean
    batch_cell_editing: boolean
    row_pinning: boolean
    highlight_search: boolean
    context_menu: boolean
    exports: boolean
    imports: boolean
    printable: boolean
    reorderable: boolean
    shareable_snapshots: boolean
    clipboard_copy?: boolean | undefined
    scheduled_reports?: boolean | undefined
    table_alerts?: boolean | undefined
    conditional_formatting?: boolean | undefined
    formula_columns_manage?: boolean | undefined
}

export interface ActionConfirmSchema {
    title: string
    message: string
    confirm_label?: string | undefined
    cancel_label?: string | undefined
}

export interface ActionFieldOption {
    value: string
    label: string
}

export interface ActionFieldCondition {
    field: string
    operator: '=' | '!=' | 'in' | 'not_in' | 'truthy' | 'falsy'
    value: unknown
}

export interface ActionFieldOptionsMap {
    field: string
    options: Record<string, ActionFieldOption[]>
}

export interface ActionFieldSchema {
    name: string
    label: string
    type: 'text' | 'textarea' | 'number' | 'select' | 'checkbox' | 'date' | (string & {})
    placeholder?: string | null | undefined
    default?: unknown
    options?: ActionFieldOption[] | undefined
    options_map?: ActionFieldOptionsMap | undefined
    required?: boolean | undefined
    rules?: readonly string[] | undefined
    visible_when?: ActionFieldCondition | null | undefined
    required_when?: ActionFieldCondition | null | undefined
    bulk_edit?: boolean | undefined
}

export interface ActionRouteSchema {
    url?: string | undefined
    method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
    dispatch: RouteDispatch
    open_in_new_tab: boolean
    payload?: Record<string, unknown> | undefined
    refresh_after: boolean
}

export interface ActionFrontendSchema {
    event: string
    data: Record<string, unknown>
}

export interface ActionModalSchema {
    component: string
    presentation?: 'modal' | 'slide_over' | undefined
    drawer_width?: 'md' | 'lg' | 'xl' | '2xl' | (string & {}) | undefined
    props?: Record<string, unknown> | undefined
    lazy?: boolean | undefined
}

export interface ActionDryRunSchema {
    enabled: true
    auto_preview: boolean
    live_preview: boolean
    live_preview_debounce_ms: number
    require_preview: boolean
    skip_ineligible: boolean
    preview_label?: string | null | undefined
}

interface ActionSchemaBase {
    key: string
    label: string
    icon: string | null
    variant: ActionVariant
    confirm: ActionConfirmSchema | null
    fields: ActionFieldSchema[]
    match_columns?: string[] | undefined
    match_reason?: string | null | undefined
    max_records?: number | undefined
    bulk_edit?: boolean | undefined
    icon_only?: boolean | undefined
    dry_run?: ActionDryRunSchema | null | undefined
    allow_partial_failures?: boolean | undefined
}

export interface FunctionActionSchema extends ActionSchemaBase {
    type: 'function'
    route: null
    frontend: null
    modal?: null | undefined
}

export interface RouteActionSchema extends ActionSchemaBase {
    type: 'route'
    route: ActionRouteSchema
    frontend: null
    modal?: null | undefined
}

export interface FrontendActionSchema extends ActionSchemaBase {
    type: 'frontend'
    route: null
    frontend: ActionFrontendSchema
    modal?: null | undefined
}

export interface ModalActionSchema extends ActionSchemaBase {
    type: 'modal'
    route: null
    frontend: null
    modal: ActionModalSchema
}

export interface DownloadActionSchema extends ActionSchemaBase {
    type: 'download'
    route: null
    frontend: null
    modal?: null | undefined
}

export interface GroupActionSchema extends ActionSchemaBase {
    type: 'group'
    actions: ActionSchema[]
    trigger_style?: 'ellipsis' | 'button' | undefined
    icon_only?: boolean | undefined
    route?: null | undefined
    frontend?: null | undefined
    modal?: null | undefined
}

export type ActionSchema =
    | FunctionActionSchema
    | RouteActionSchema
    | FrontendActionSchema
    | ModalActionSchema
    | DownloadActionSchema
    | GroupActionSchema

export interface ColumnComponentInteractionSchema {
    name: string
    confirm?: ActionConfirmSchema | null | undefined
}

export interface ColumnComponentSchema {
    name: string
    props: Record<string, unknown>
    interactions: ColumnComponentInteractionSchema[]
}

export interface ApprovalStatusCellSchemaProps {
    show_sla_badge: boolean
    show_quorum_count: boolean
    compact: boolean
    stage_count: number
}

export type IncludeSection = 'schema' | 'counts' | 'summaries' | 'groups' | 'charts' | 'rows'

export interface VirtualizationSchema {
    enabled: boolean
    chunk_size: number
    row_height: number | null
}

export interface ColumnSchema {
    key: string
    label: string
    description: string | null
    unit: string | null
    dynamic: boolean
    align: ColumnAlignment
    sortable: boolean
    nulls: NullsPosition | null
    searchable: boolean
    toggleable: boolean
    hidden_by_default: boolean
    pinnable: boolean
    default_pin: PinPosition | null
    width: string | null
    min_width: string | null
    max_width?: string | null | undefined
    resizable?: boolean | undefined
    wrap?: WrapMode | undefined
    mobile_primary?: boolean | undefined
    mobile_badge?: boolean | undefined
    mobile_hidden?: boolean | undefined
    priority?: number | undefined
    component: ColumnComponentSchema
    meta: Record<string, unknown>
}

export interface FilterOption {
    value: string
    label: string
    tone?: SemanticTone | undefined
}

export type QueryBuilderFieldType = 'text' | 'number' | 'enum' | 'date' | 'boolean'

export interface QueryBuilderFieldSchema {
    key: string
    label: string
    type: QueryBuilderFieldType
    options?: FilterOption[] | undefined
    operators?: string[] | undefined
    multiplier?: number | undefined
}

export interface RowLockConfigSchema {
    ttl_seconds: number
    heartbeat_seconds: number
    block_other_editors: boolean
}

export interface ReorderConfigSchema {
    column: string
    allow_while_filtered?: boolean | undefined
}

export interface FilterSchema {
    key: string
    label: string
    type: FilterType
    placeholder: string | null
    default: FilterValue | undefined
    options?: FilterOption[] | undefined
    fields?: QueryBuilderFieldSchema[] | undefined
    max_depth?: number | undefined
    max_rules?: number | undefined
    multiple?: boolean | undefined
    searchable?: boolean | undefined
    async?: boolean | undefined
    depends_on?: string | null | undefined
    disabled_when_parent_empty?: boolean | undefined
    clear_on_parent_change?: boolean | undefined
    multiplier?: number | undefined
    meta: Record<string, unknown>
}

export interface FilterPresetSchema {
    key: string
    label: string
}

export interface TableTabSchema {
    key: string
    label: string
    badge_tone: SemanticTone
    resets_filters?: boolean | undefined
    defaults:
        | ({
              columns?: string[] | undefined
              sort?: SortClause[] | undefined
              view_mode?: string | undefined
          } & Record<string, unknown>)
        | null
}

export interface GridColumnsConfig {
    sm?: number | undefined
    md?: number | undefined
    lg?: number | undefined
}

export interface GridViewModeProps {
    columns?: GridColumnsConfig | number | undefined
    items_per_row?: number | undefined
    rows_per_page_options?: readonly number[] | undefined
    default_rows_per_page?: number | undefined
    sm?: number | undefined
    md?: number | undefined
    lg?: number | undefined
    cover_column?: string | null | undefined
    title_column?: string | null | undefined
    subtitle_column?: string | null | undefined
    badge_column?: string | null | undefined
    meta_columns?: readonly string[] | undefined
}

export type TreeLoadStrategy = 'lazy' | 'eager'

export type TreeStorage = 'adjacency_list' | 'materialized_path' | 'nested_set'

export type TreeSelectionMode = 'independent' | 'cascade_descendants'

export type TreeRollupScope = 'descendants_only' | 'self_and_descendants'

export interface TreeRollupColumnSchema {
    key: string
    aggregate: 'sum' | 'count' | 'min' | 'max' | 'avg' | 'custom'
    label: string
    scope: TreeRollupScope
}

export interface TreeGridViewProps {
    strategy: TreeLoadStrategy
    storage: TreeStorage
    hierarchy_column: string | null
    max_depth: number
    default_expanded_depth: number
    children_per_page: number
    indent_px: number
    show_connectors: boolean
    show_child_counts: boolean
    include_ancestors_on_match: boolean
    selection_mode: TreeSelectionMode
    can_reparent: boolean
    allow_root_drop: boolean
    has_order_column: boolean
    rollups: Record<string, TreeRollupColumnSchema>
}

export type GanttSnapUnit = 'day' | 'hour'
export type GanttCapacityPeriod = 'day' | 'week'

export interface GanttResourceLaneSpec {
    key: string
    label: string
    capacity?: number | null | undefined
    tone?: SemanticTone | null | undefined
    avatar?: string | null | undefined
    group?: string | null | undefined
}

export interface GanttCapacityConfigSchema {
    enabled: boolean
    effort_column: string | null
    unit: string
    default_capacity: number | null
    per: GanttCapacityPeriod
    warning_threshold: number
    danger_threshold: number
}

export interface GanttViewModeProps {
    date_paginated?: boolean | undefined
    start_date_column: string
    end_date_column?: string | null | undefined
    title_column?: string | null | undefined
    subtitle_column?: string | null | undefined
    tone_column?: string | null | undefined
    progress_column?: string | null | undefined
    resource_column?: string | null | undefined
    unassigned_label?: string | undefined
    allow_unassigned_reassign?: boolean | undefined
    collapsible_resources?: boolean | undefined
    default_collapsed_resources?: boolean | undefined
    resources?: readonly GanttResourceLaneSpec[] | undefined
    default_period?: DatePeriod | undefined
    allowed_periods?: readonly DatePeriod[] | undefined
    snap_unit?: GanttSnapUnit | undefined
    working_days?: readonly number[] | null | undefined
    show_today_line?: boolean | undefined
    has_dependencies?: boolean | undefined
    capacity?: GanttCapacityConfigSchema | null | undefined
    can_reschedule?: boolean | undefined
    can_resize?: boolean | undefined
    can_reassign?: boolean | undefined
}

export interface TableViewModeSchema {
    key: string
    label: string
    icon: string | null
    component: string
    default: boolean
    date_paginated?: boolean | undefined
    props: Record<string, unknown>
}

export interface ColumnGroupSchema {
    key: string
    label: string
    columns: string[]
    align?: ColumnAlignment | undefined
    meta?: Record<string, unknown> | undefined
}

export interface ColumnSetSchema {
    key: string
    label: string
    columns: string[]
}

export interface SelectionConfigSchema {
    enabled: boolean
    select_all_matching: boolean
    summaries: string[]
    match_columns: string[]
    match_reason: string | null
    pin_selected_rows?: boolean | undefined
}

export interface RowActionsMenuSchema {
    enabled: boolean
    label?: string | null | undefined
    trigger_style?: 'ellipsis' | 'button' | undefined
}

export type SelectionSchema = SelectionConfigSchema

export interface EmptyStateSchema {
    heading: string
    description: string
    icon: string | null
    action: ActionSchema | null
    filtered_heading: string
    filtered_description: string
}

export interface SearchSchema {
    placeholder: string
    debounce_ms: number
    min_length: number
    max_length: number
    structured?: boolean | undefined
}

export type XlsxMultiSelectMode = 'delimited' | 'slots' | 'child_sheet' | 'matrix'

export interface ExportXlsxLayoutOption {
    key: XlsxMultiSelectMode
    label: string
    description?: string | undefined
}

export interface ExportFormatSchema {
    key: string
    label: string
}

export type RedactionStrategy =
    | 'allow'
    | 'mask'
    | 'partial_mask'
    | 'hash'
    | 'omit'
    | 'static'

export interface ExportReasonPresetSchema {
    code: string
    label: string
    requires_note: boolean
}

export interface ExportReasonSchema {
    required: boolean
    min_length: number
    max_length: number
    presets: ExportReasonPresetSchema[]
    allow_custom_reason: boolean
}

export interface ExportQuotaLimitsSchema {
    actor_rows_per_hour?: number | null | undefined
    actor_rows_per_day?: number | null | undefined
    actor_jobs_per_day?: number | null | undefined
    tenant_rows_per_day?: number | null | undefined
    tenant_jobs_per_day?: number | null | undefined
}

export interface ExportApprovalHintsSchema {
    enabled: boolean
    row_threshold: number | null
    triggers_on_sensitive_columns: boolean
    triggers_on_unmasked_columns: boolean
    ttl_minutes: number
}

export interface ExportGovernanceSchema {
    reason?: ExportReasonSchema | null | undefined
    redaction_profile?: string | null | undefined
    redaction_profile_label?: string | null | undefined
    /** Per-column effective strategy for current actor; only non-'allow' columns listed. */
    column_redactions: Record<string, RedactionStrategy>
    quota_limits?: ExportQuotaLimitsSchema | null | undefined
    approval?: ExportApprovalHintsSchema | null | undefined
}

export interface ExportSchema {
    formats: ExportFormatSchema[]
    allow_column_selection: boolean
    allow_scope_selection: boolean
    governance?: ExportGovernanceSchema | null | undefined
    xlsx_layouts?: ExportXlsxLayoutOption[] | undefined
    default_xlsx_layout?: XlsxMultiSelectMode | undefined
}

export interface ImportColumnSchema {
    key: string
    label: string
    required: boolean
    default: unknown
}

export interface ImportCompanionSheetSchema {
    key: string
    sheet_name: string
    label: string
    role: 'child' | 'matrix'
    parent_key: string
    sync_mode?: 'replace' | 'append' | 'upsert' | undefined
}

export interface ImportSchema {
    formats: string[]
    max_rows: number
    max_file_size_kb: number
    columns: ImportColumnSchema[]
    default_xlsx_layout?: XlsxMultiSelectMode | undefined
    companion_sheets?: ImportCompanionSheetSchema[] | undefined
}

export interface LinkedFromSchema {
    source_table: string
    target_filter: string
    source_key?: string | undefined
    empty_behavior?: 'show_all' | 'show_empty' | undefined
}

export interface PrintableConfigSchema {
    title?: string | null | undefined
    landscape?: boolean | undefined
}

export interface MobileLayoutSchema {
    mode: 'scroll' | 'cards' | 'auto'
    breakpoint: string
}

export interface QuickCreateSchema {
    position?: 'top' | 'bottom' | undefined
    trigger_label?: string | null | undefined
    fields: ActionFieldSchema[]
}

export interface BroadcastSchema {
    channel: string
    events: string[]
    mode: 'banner' | 'auto_refresh' | 'patch_row'
}

export interface RowComponentSchema {
    name: string
    props: Record<string, unknown>
    interactions: ColumnComponentInteractionSchema[]
    presentation?: 'inline' | 'slide_over' | undefined
    drawer_width?: 'md' | 'lg' | 'xl' | '2xl' | (string & {}) | undefined
    allow_multiple?: boolean | undefined
    mode?: 'lazy' | 'eager' | undefined
}

export interface GroupByOptionSchema {
    key: string
    label: string
}

export type FormattingPrecedence = 'php_wins' | 'user_wins'
export type FormattingMergeStrategy = 'first_match' | 'merge'
export type FormattingScope = 'cell' | 'row'
export type FormattingEmphasis = 'subtle' | 'tinted' | 'border_start'
export type FormattingFontWeight = 'normal' | 'medium' | 'semibold' | 'bold'
export type FormattingTextDecoration = 'none' | 'line_through' | 'underline'

export type CuratedPaletteToken =
    | 'emerald'
    | 'sky'
    | 'amber'
    | 'rose'
    | 'indigo'
    | 'violet'
    | 'teal'
    | 'slate'

export type FormattingIndicatorIcon =
    | 'alertCircle'
    | 'check'
    | 'info'
    | 'clock'
    | 'sparkles'
    | 'lock'
    | 'pin'
    | 'arrowUp'
    | 'arrowDown'

export type FormattingOperator =
    | 'equals'
    | 'not_equals'
    | 'gt'
    | 'gte'
    | 'lt'
    | 'lte'
    | 'between'
    | 'contains'
    | 'not_contains'
    | 'starts_with'
    | 'ends_with'
    | 'in'
    | 'not_in'
    | 'is_null'
    | 'is_not_null'
    | 'is_empty'
    | 'is_not_empty'
    | 'is_true'
    | 'is_false'
    | 'on'
    | 'before'
    | 'after'
    | 'within_days'
    | 'in_last_days'
    | 'in_next_days'
    | 'is_today'
    | 'is_past'
    | 'is_future'

export interface FormattingFieldSchema {
    key: string
    label: string
    type: QueryBuilderFieldType
    operators: FormattingOperator[]
    column_compare_operators: FormattingOperator[]
    options?: FilterOption[] | undefined
    multiplier?: number | undefined
}

export interface ConditionalFormattingConfigSchema {
    can_manage: boolean
    max_rules: number
    max_condition_depth: number
    max_predicates_per_rule: number
    max_in_values: number
    precedence: FormattingPrecedence
    merge_strategy: FormattingMergeStrategy
    allow_row_scope: boolean
    allow_cell_scope: boolean
    allow_column_comparison: boolean
    allow_curated_palette: boolean
    allow_export_styling: boolean
    fields: FormattingFieldSchema[]
}

export type FormulaOutputFormat = 'number' | 'money' | 'text' | 'boolean' | 'date'

export interface FormulaReferenceColumnSchema {
    key: string
    label: string
    value_type: 'number' | 'money' | 'text' | 'boolean' | 'date' | 'unknown'
    sql_compilable: boolean
}

export interface FormulaFunctionDocSchema {
    name: string
    signature: string
    description: string
    sql_compilable: boolean
}

export interface FormulaColumnMetaSchema {
    id: string
    key: string
    label: string
    expression: string
    format: FormulaOutputFormat
    decimals?: number | undefined
    currency?: string | null | undefined
    suffix?: string | null | undefined
    sql_sortable: boolean
    can_edit: boolean
    can_delete: boolean
}

export interface TableFormulasSchema {
    max_columns: number
    max_expression_length: number
    allow_sql_sort: boolean
    referenceable_columns: FormulaReferenceColumnSchema[]
    functions: FormulaFunctionDocSchema[]
    definitions: FormulaColumnMetaSchema[]
}

export interface TableSchema {
    name: string
    schema_version: number
    inertia_prop: string
    url_param_prefix: string | null
    transport: TransportMode
    row_key: string
    pagination_mode: PaginationMode
    auto_load_on_scroll?: boolean | undefined
    top_scrollbar?: boolean | undefined
    max_height?: string | null | undefined
    virtualization?: VirtualizationSchema | null | undefined
    count_strategy?: CountStrategy | undefined
    per_page_options: number[]
    default_per_page: number
    default_sort: SortClause[]
    capabilities: TableCapabilities
    locale: string
    dir: 'ltr' | 'rtl'
    timezone: string
    i18n: Record<string, unknown>
    theme?: string | undefined
    view_modes: TableViewModeSchema[]
    group_by_options: GroupByOptionSchema[]
    column_sets: ColumnSetSchema[]
    charts_enabled: boolean
    filter_layout: FilterLayout
    selection: SelectionConfigSchema
    quick_create: QuickCreateSchema | null
    mobile_layout: MobileLayoutSchema
    broadcast: BroadcastSchema | null
    poll_interval_ms: number | null
    poll_include?: IncludeSection[] | undefined
    default_density: TableDensity
    column_groups: ColumnGroupSchema[]
    tabs: TableTabSchema[]
    filter_presets?: FilterPresetSchema[] | undefined
    header_actions: ActionSchema[]
    empty_state: EmptyStateSchema
    search: SearchSchema | null
    row_component: RowComponentSchema | null
    columns: ColumnSchema[]
    filters: FilterSchema[]
    row_actions: ActionSchema[]
    row_actions_menu?: RowActionsMenuSchema | null | undefined
    bulk_actions: ActionSchema[]
    exports: ExportSchema | null
    imports?: ImportSchema | null | undefined
    linked_from?: LinkedFromSchema | null | undefined
    printable_config?: PrintableConfigSchema | null | undefined
    preference_driver: string
    state_driver?: string | undefined
    url_history_mode?: 'push' | 'replace' | undefined
    command_palette?: boolean | undefined
    lock_config?: RowLockConfigSchema | null | undefined
    reorder_config?: ReorderConfigSchema | null | undefined
    scheduled_reports?: ScheduledReportsSchema | null | undefined
    alerts?: TableAlertsSchema | null | undefined
    conditional_formatting?: ConditionalFormattingConfigSchema | null | undefined
    formulas?: TableFormulasSchema | null | undefined
}

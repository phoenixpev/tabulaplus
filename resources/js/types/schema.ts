import type { FilterValue, SortClause } from './state'
import type { ScheduledReportsSchema, TableAlertsSchema } from './automations'
import type { TableHygieneSchema } from './hygiene'

export type {
    HygieneRuleType,
    HygieneSeverity,
    TableHygieneRuleSchema,
    TableHygieneSchema,
} from './hygiene'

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
    import_mapping_profiles: boolean
    printable: boolean
    reorderable: boolean
    shareable_snapshots: boolean
    clipboard_copy?: boolean | undefined
    wrap_toggle?: boolean | undefined
    record_merge?: boolean | undefined
    scheduled_reports?: boolean | undefined
    table_alerts?: boolean | undefined
    conditional_formatting?: boolean | undefined
    formula_columns_manage?: boolean | undefined
    attachments?: boolean | undefined
    attachments_upload?: boolean | undefined
    attachments_delete?: boolean | undefined
    ai_query?: boolean | undefined
    ai_summarize?: boolean | undefined
    ai_import_assist?: boolean | undefined
    ai_column_visibility?: boolean | undefined
    ai_column_layout?: boolean | undefined
    ai_pin_rows?: boolean | undefined
    ai_compare_rows?: boolean | undefined
    ai_actions?: boolean | undefined
    ai_bulk_actions?: boolean | undefined
    ai_batch_edits?: boolean | undefined
    ai_conditional_formatting?: boolean | undefined
    ai_formula_columns?: boolean | undefined
    ai_saved_views?: boolean | undefined
    ai_quick_create?: boolean | undefined
    ai_export_prefill?: boolean | undefined
    ai_schedule_prefill?: boolean | undefined
    ai_alert_prefill?: boolean | undefined
    ai_view_navigation?: boolean | undefined
    ai_multi_turn?: boolean | undefined
    ai_multi_language?: boolean | undefined
    ai_outlier_investigation?: boolean | undefined
    ai_what_if_simulation?: boolean | undefined
    ai_row_drill_down?: boolean | undefined
    ai_approval_triage?: boolean | undefined
    ai_diagnostics?: boolean | undefined
    ai_chart_composer?: boolean | undefined
    ai_copyable_brief?: boolean | undefined
    ai_voice_input?: boolean | undefined
    ai_prompt_library?: boolean | undefined
    ai_unit_grounding?: boolean | undefined
    ai_value_hints?: boolean | undefined
    ai_clarification_chips?: boolean | undefined
    ai_dry_run_preview?: boolean | undefined
    ai_feedback?: boolean | undefined
    ai_intent_routing?: boolean | undefined
    ai_compound_proposals?: boolean | undefined
    ai_transient_highlights?: boolean | undefined
    ai_column_resize?: boolean | undefined
    change_history?: boolean | undefined
    frozen_snapshots?: boolean | undefined
    break_glass_reveal?: boolean | undefined
    comments?: boolean | undefined
    period_comparison?: boolean | undefined
    multi_level_grouping?: boolean | undefined
    pivot_view?: boolean | undefined
    chart_cross_filter?: boolean | undefined
    fx_normalization?: boolean | undefined
    public_embed?: boolean | undefined
    embed_read_only?: boolean | undefined
    feeds?: boolean | undefined
    partner_portal?: boolean | undefined
    range_selection?: boolean | undefined
    fill_handle?: boolean | undefined
    multi_cell_paste?: boolean | undefined
    find_replace?: boolean | undefined
    find_replace_edit?: boolean | undefined
    data_hygiene?: boolean | undefined
    duplicate_detection?: boolean | undefined
}

export interface ActionConfirmSchema {
    title: string
    message: string
    confirm_label?: string | undefined
    cancel_label?: string | undefined
}

export type ActionConfirmConfig = ActionConfirmSchema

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

export interface ActionFieldMoneyMeta {
    currency: string | null
    currency_field: string | null
    in_minor_units: boolean | null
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
    money?: ActionFieldMoneyMeta | undefined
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

export type MergeFieldStrategy = 'pick' | 'concat_unique' | 'max' | 'min' | 'custom'

export type DuplicateDisposition = 'soft_delete' | 'archive' | 'delete' | 'custom'

export interface ActionMergeConfigSchema {
    min_rows: number
    max_rows: number
    differences_only_default: boolean
    disposition: DuplicateDisposition
    has_danger_confirm: boolean
    danger_confirm_phrase?: string | null | undefined
    danger_confirm_title?: string | null | undefined
    danger_confirm_message?: string | null | undefined
    has_approval_gate: boolean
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
    min_rows?: number | undefined
    max_rows?: number | undefined
    bulk_edit?: boolean | undefined
    icon_only?: boolean | undefined
    dry_run?: ActionDryRunSchema | null | undefined
    merge_config?: ActionMergeConfigSchema | null | undefined
    allow_partial_failures?: boolean | undefined
    ai_callable?: boolean | undefined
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

export interface BreakGlassReasonCodeSchema {
    code: string
    label: string
    requires_note: boolean
}

export interface BreakGlassRevealSchema {
    ttl_seconds: number
    reason_required: boolean
    reason_min_length: number
    reason_max_length: number
    reason_codes: BreakGlassReasonCodeSchema[]
    allow_custom_note: boolean
    allow_copy: boolean
    audit_copy: boolean
    require_recent_auth: boolean
    rate_limit: { max: number | null; decay_seconds: number; scope: string } | null
    blur_on_window_lose_focus: boolean
    remask_on_print: boolean
}

export interface MaskedTextCellSchemaProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    revealable?: boolean | undefined
    auto_hide_seconds?: number | undefined
    break_glass?: BreakGlassRevealSchema | null | undefined
}

export interface AttachmentCellSchemaProps {
    multiple: boolean
    max_files: number
    max_file_size_kb: number
    accepted_mimes: string[]
    accepted_label?: string | null | undefined
    allow_upload: boolean
    allow_delete: boolean
    allow_download: boolean
    show_thumbnails: boolean
    max_inline_thumbnails: number
    empty_text?: string | null | undefined
}

export type IncludeSection =
    | 'schema'
    | 'counts'
    | 'summaries'
    | 'groups'
    | 'charts'
    | 'rows'
    | 'pivot'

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
    comparison?: ColumnComparisonSchema | null | undefined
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

export interface ExportGovernanceHintSchema {
    reason?: {
        required: boolean
        [key: string]: unknown
    } | null | undefined
    [key: string]: unknown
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

export type PdfPaperSize = 'a4' | 'letter' | 'legal'

export type PdfOrientation = 'auto' | 'portrait' | 'landscape'

export interface PdfExportSchema {
    default_paper: PdfPaperSize
    default_orientation: PdfOrientation
    allow_orientation_selection: boolean
    max_rows: number
}

export interface ExportSchema {
    formats: ExportFormatSchema[]
    allow_column_selection: boolean
    allow_scope_selection: boolean
    xlsx_layouts?: ExportXlsxLayoutOption[] | undefined
    default_xlsx_layout?: XlsxMultiSelectMode | undefined
    pdf?: PdfExportSchema | null | undefined
    governance?: ExportGovernanceSchema | ExportGovernanceHintSchema | null | undefined
}

export type FeedFormat = 'ics' | 'csv' | 'json'

export interface TableFeedsSchema {
    enabled: true
    formats: readonly FeedFormat[]
    can_create: boolean
    default_ttl_days: number
    max_ttl_days: number
    max_rows: number
    has_calendar_source: boolean
}

export interface TablePartnerPortalSchema {
    enabled: true
    label: string
    expires_at: string
    scope_summary: string | null
    require_otp: boolean
    allow_comments: boolean
    allow_attachments: boolean
    allow_exports: boolean
}

export interface BatchEditingSchema {
    max_changes_per_batch: number
    transactional: boolean
}

export type PivotCalculation = 'value' | 'pct_row' | 'pct_col' | 'pct_grand_total'

export type PivotDateBucket = 'day' | 'week' | 'month' | 'quarter' | 'year'

export interface PivotDrillThroughBinding {
    filter_key: string
    filter_type: 'select' | 'multi_select' | 'boolean' | 'date_range'
    date_bucket?: PivotDateBucket | null | undefined
}

export interface PivotDimensionSchema {
    key: string
    label: string
    axes: readonly ('row' | 'col')[]
    date_bucket?: PivotDateBucket | null | undefined
    drill_through?: PivotDrillThroughBinding | null | undefined
}

export interface PivotMeasureSchema {
    key: string
    label: string
    aggregate: 'sum' | 'avg' | 'min' | 'max' | 'count'
    format: 'number' | 'money' | 'percent'
    currency?: string | null | undefined
    in_cents?: boolean | undefined
    decimals?: number | undefined
}

export interface PivotViewModeProps {
    dimensions: readonly PivotDimensionSchema[]
    measures: readonly PivotMeasureSchema[]
    default_rows: readonly string[]
    default_cols: readonly string[]
    default_measures: readonly string[]
    allowed_calculations: readonly PivotCalculation[]
    default_calculation: PivotCalculation
    show_row_totals: boolean
    show_col_totals: boolean
    show_grand_total: boolean
    allow_drill_through: boolean
    max_row_dimensions: number
    max_col_dimensions: number
    max_measures: number
    max_rows: number
    max_columns: number
    max_cells: number
}

export type FxRateMode = 'spot' | 'transaction_date'

export type FxFallbackBehavior = 'omit_unconvertible' | 'keep_native' | 'fail'

export interface TableFxSchema {
    enabled: true
    default_currency: string | null
    active_currency?: string | undefined
    allowed_currencies: readonly string[]
    allow_native: boolean
    allow_user_toggle: boolean
    rate_mode: FxRateMode
    fallback_behavior: FxFallbackBehavior
    show_native_subtitle: boolean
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

export type ImportTransformType =
    | 'trim'
    | 'lowercase'
    | 'uppercase'
    | 'titlecase'
    | 'regex_replace'
    | 'default_if_empty'
    | 'parse_number'
    | 'parse_boolean'
    | 'format_date'
    | 'map_values'
    | 'split_delimiter'

export type ImportMatchMode = 'insert_only' | 'upsert' | 'update_only' | 'skip_duplicates'

export type ImportProfileVisibility = 'personal' | 'team' | 'preset'

export interface ImportTransformRule {
    type: ImportTransformType
    params?: Record<string, unknown> | undefined
}

export interface ImportMappingProfile {
    id: string
    table_name?: string | undefined
    name: string
    description: string | null
    visibility: ImportProfileVisibility
    is_preset?: boolean | undefined
    is_default: boolean
    header_signature?: string | null | undefined
    mapping: Record<string, string>
    header_aliases: Record<string, string>
    slot_mappings: Record<string, string[]>
    sheet_mappings: Record<string, string>
    transforms: Record<string, ImportTransformRule[]>
    column_defaults: Record<string, string | number | boolean | null>
    match_mode: ImportMatchMode
    can_edit?: boolean | undefined
    can_delete?: boolean | undefined
    owner_id?: string | null | undefined
    tenant_scope?: string | null | undefined
    created_at?: string | null | undefined
    updated_at?: string | null | undefined
}

export interface ImportMappingProfileSchemaConfig {
    enabled: boolean
    can_manage: boolean
    can_share: boolean
    store_server_backed: boolean
    auto_apply_threshold: number | null
    max_profiles_per_table: number
    allow_custom_transforms: boolean
    allow_default_values: boolean
    allow_match_mode_override: boolean
    default_match_mode: ImportMatchMode
    available_transforms: ImportTransformType[]
    available_match_modes: ImportMatchMode[]
    upsert_by: string[]
    preset_profiles: ImportMappingProfile[]
    max_transforms_per_column?: number | undefined
}

export interface ImportSchema {
    formats: string[]
    max_rows: number
    max_file_size_kb: number
    columns: ImportColumnSchema[]
    default_xlsx_layout?: XlsxMultiSelectMode | undefined
    companion_sheets?: ImportCompanionSheetSchema[] | undefined
    mapping_profiles?: ImportMappingProfileSchemaConfig | null | undefined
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
    value_type: 'number' | 'money' | 'text' | 'boolean' | 'date' | 'unknown' | (string & {})
    sql_compilable: boolean
    description?: string | null | undefined
    unit?: string | null | undefined
}

export interface FormulaFunctionDocSchema {
    name: string
    signature: string
    description: string
    sql_compilable: boolean
    min_args?: number | undefined
    max_args?: number | undefined
}

export interface FormulaColumnMetaSchema {
    id: string
    key: string
    label: string
    expression: string
    format: FormulaOutputFormat
    decimals?: number | null | undefined
    currency?: string | null | undefined
    currency_code?: string | null | undefined
    prefix?: string | null | undefined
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

export type AiResponseLocaleMode = 'table_locale' | 'match_prompt'

export interface TableAiDrillDownOptionSchema {
    key: string
    label: string
}

export interface TableAiRowDrillDownSchema {
    enabled: boolean
    can_open_detail: boolean
    link_bus_mode: 'auto' | 'enabled' | 'disabled'
    presentation: 'inline' | 'slide_over' | null
    detail_tabs: TableAiDrillDownOptionSchema[]
    sub_tables: TableAiDrillDownOptionSchema[]
    linked_tables: TableAiDrillDownOptionSchema[]
}

export interface TableAiPromptLibrarySchema {
    enabled: boolean
    can_save: boolean
    can_share: boolean
    max_saved_prompts: number
    code_prompt_count: number
}
export interface TableAiSchema {
    query: boolean
    summarize: boolean
    import_assist: boolean
    column_visibility?: boolean | undefined
    column_layout?: boolean | undefined
    pin_rows?: boolean | undefined
    pin_rows_max?: number | undefined
    compare_rows?: boolean | undefined
    compare_rows_min?: number | undefined
    compare_rows_max?: number | undefined
    actions?: boolean | undefined
    bulk_actions?: boolean | undefined
    require_typed_confirm_for_danger?: boolean | undefined
    batch_edits?: boolean | undefined
    batch_edit_max_changes?: number | undefined
    batch_edit_example_prompts?: string[] | undefined
    conditional_formatting?: boolean | undefined
    formula_columns?: boolean | undefined
    saved_views?: boolean | undefined
    quick_create?: boolean | undefined
    export_prefill?: boolean | undefined
    schedule_prefill?: boolean | undefined
    alert_prefill?: boolean | undefined
    view_navigation?: boolean | undefined
    multi_language?: boolean | undefined
    response_locale_mode?: AiResponseLocaleMode | undefined
    outlier_investigation?: boolean | undefined
    what_if_simulation?: boolean | undefined
    diagnostics?: boolean | undefined
    diagnostics_max_row_keys?: number | undefined
    chart_composer?: boolean | undefined
    chart_types?: readonly ('bar' | 'line' | 'area' | 'donut')[] | undefined
    copyable_brief?: boolean | undefined
    copyable_brief_default_snapshot?: boolean | undefined
    copyable_brief_audit?: boolean | undefined
    brief_title?: string | null | undefined
    snapshot_ttl_days?: number | null | undefined
    voice_input?: boolean | undefined
    voice_auto_submit_to_preview?: boolean | undefined
    voice_max_duration_seconds?: number | undefined
    prompt_library?: TableAiPromptLibrarySchema | null | undefined
    max_prompt_length: number
    max_quick_create_snippet_length?: number | undefined
    merge_mode: 'merge' | 'replace'
    formatting_merge_mode?: 'merge' | 'replace' | undefined
    example_prompts: string[]
    formatting_example_prompts?: string[] | undefined
    formula_example_prompts?: string[] | undefined
    quick_create_example_snippets?: readonly string[] | undefined
    what_if_example_prompts?: readonly string[] | undefined
    allow_row_sample: boolean
    multi_turn?: boolean | undefined
    max_turns?: number | undefined
    row_drill_down?: TableAiRowDrillDownSchema | null | undefined
    approval_triage?: boolean | undefined
    approval_triage_chain_key?: string | null | undefined
    approval_triage_handoff_mode?: 'feat14_confirm_modal' | 'feat03_filter_and_select' | null | undefined
    approval_triage_example_prompts?: string[] | undefined
    unit_grounding?: boolean | undefined
    value_hints?: boolean | undefined
    clarification_chips?: boolean | undefined
    clarification_confidence_threshold?: number | undefined
    dry_run_preview?: boolean | undefined
    dry_run_preview_max_scan_rows?: number | undefined
    intent_routing?: boolean | undefined
    intent_routing_max_capabilities?: number | undefined
    two_stage_schemas?: boolean | undefined
    compound_proposals?: boolean | undefined
    transient_highlights?: boolean | undefined
}

export interface ChangeHistoryTrackedColumnSchema {
    key: string
    label: string
    revertible: boolean
    redacted: boolean
}

export interface TableChangeHistorySchema {
    enabled: true
    per_page: number
    drawer_width: 'md' | 'lg' | 'xl' | '2xl'
    point_in_time_diff: boolean
    show_ip: boolean
    show_user_agent: boolean
    show_in_row_actions_menu: boolean
    show_in_context_menu: boolean
    can_revert_field: boolean
    can_restore_version: boolean
    require_revert_reason: boolean
    revert_reason_min_length: number
    revert_uses_approval: boolean
    tracked_columns: ChangeHistoryTrackedColumnSchema[]
}

export interface TableFrozenSnapshotsSchema {
    can_create: boolean
    can_view: boolean
    can_sign_off: boolean
    can_delete: boolean
    can_export: boolean
    export_formats: readonly string[]
    can_diff_live: boolean
    require_period_label: boolean
    require_attestation_note: boolean
    sign_off_roles: readonly string[]
    required_sign_offs: number
    disallow_creator_sign_off: boolean
    default_retention_days: number | null
    is_permanently_locked: boolean
    max_rows: number
}

export interface TableCommentsSchema {
    enabled: true
    allow_cell_comments: boolean
    allow_replies: boolean
    allow_resolve: boolean
    track_unread: boolean
    mentions_enabled: boolean
    show_row_indicator: boolean
    show_cell_indicators: boolean
    can_create: boolean
    can_resolve: boolean
    can_moderate: boolean
    max_body_length: number
    max_mentions: number
    edit_window_minutes: number | null
    drawer_width: 'md' | 'lg' | 'xl' | '2xl' | (string & {})
    commentable_columns: readonly string[]
}

export type ComparisonMode =
    | 'off'
    | 'previous_period'
    | 'mom'
    | 'qoq'
    | 'yoy'
    | 'custom'

export type ComparisonPolarity = 'higher_is_better' | 'lower_is_better' | 'neutral'

export type ComparisonFormat = 'delta_and_percent' | 'percent_only' | 'delta_only'

export type ZeroBaselineBehavior = 'na' | 'new' | 'infinity_cap'

export interface PeriodComparisonSchema {
    enabled: true
    date_column: string | null
    date_filter_key: string | null
    allowed_modes: readonly Exclude<ComparisonMode, 'off'>[]
    default_mode: ComparisonMode
    default_polarity: ComparisonPolarity
    default_format: ComparisonFormat
    zero_baseline_behavior: ZeroBaselineBehavior
    infinity_cap_percent: number
    compare_summaries: boolean
    compare_groups: boolean
    row_comparison_enabled: boolean
    sparkline_buckets: number
    max_window_days: number
    allow_custom_range: boolean
}

export interface ColumnComparisonSchema {
    enabled: boolean
    polarity: ComparisonPolarity
    format: ComparisonFormat
    zero_baseline: ZeroBaselineBehavior
    sparkline: boolean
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
    frozen_snapshots?: TableFrozenSnapshotsSchema | null | undefined
    ai?: TableAiSchema | null | undefined
    change_history?: TableChangeHistorySchema | null | undefined
    comments?: TableCommentsSchema | null | undefined
    period_comparison?: PeriodComparisonSchema | null | undefined
    max_group_levels?: number | undefined
    fx?: TableFxSchema | null | undefined
    feeds?: TableFeedsSchema | null | undefined
    partner_portal?: TablePartnerPortalSchema | null | undefined
    batch_editing?: BatchEditingSchema | null | undefined
    hygiene?: TableHygieneSchema | null | undefined
}

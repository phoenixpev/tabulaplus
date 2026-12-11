import type { PageProps } from '@inertiajs/core'
import type {
    DataTableUiClasses,
    TableAiSchema,
    TableCapabilities,
} from '@tabula'
import type { CountStrategy, TransportMode } from '@tabula/headless'
import type { OrderCategory, OrderStatus } from '@/types/orders'

/**
 * Mapped object alias preserving exact properties of generated `tabula.d.ts` cell interfaces
 * while providing an implicit index signature required by `Record<string, unknown>` generics.
 */
export type TabulaCellRecord<T> = { [K in keyof T]: T[K] }

export interface DemoOrderCells extends Record<string, unknown> {
    order_number: string
    customer_name: string
    status: OrderStatus
    category: OrderCategory
    amount_cents: number
    items_count: number
    is_priority: boolean
    shipped_at: string | null
    ordered_at: string
}

export interface HeadlessOrderCells extends Record<string, unknown> {
    order_number: string
    customer_name: string
    status: OrderStatus
    category: OrderCategory
    items_count: number
    amount_cents: number
    ordered_at: string
}

export interface DemoOrdersShowcaseState {
    pagination_mode: 'offset' | 'simple' | 'cursor' | 'load_more'
    count_strategy: CountStrategy
    transport_mode: TransportMode
}

export interface DemoPaginatedPagesMode {
    url_history_mode: 'push' | 'replace'
    transport: 'inertia' | 'tanstack-query'
}

export type DemoPersonaRole = 'admin' | 'manager' | 'viewer' | 'guest'

export interface DemoPersona {
    role: DemoPersonaRole
    name: string
    email: string | null
}

export interface DemoPersonaOption {
    role: DemoPersonaRole
    label: string
    summary: string
}

export type DemoPrefillPreset = 'all' | 'query' | 'rows' | 'selection' | 'drafts'

export type DemoNavGroupKey =
    | 'core'
    | 'cells-views'
    | 'relationships-io'
    | 'theming-dx'
    | 'enterprise-gov'
    | 'automation-ai'
    | 'scale'

export interface DemoNavGroupMeta {
    key: DemoNavGroupKey
    label: string
}

export interface DemoNavItem {
    key: string
    group: DemoNavGroupKey
    label: string
    href: string
    description: string
    active: boolean
}

export const DEMO_NAV_GROUPS: readonly DemoNavGroupMeta[] = [
    { key: 'core', label: 'Core & Querying' },
    { key: 'cells-views', label: 'Cells, Actions & Views' },
    { key: 'relationships-io', label: 'Relationships, Import & Export' },
    { key: 'theming-dx', label: 'Theming, Plugins & Extending' },
    { key: 'enterprise-gov', label: 'Enterprise, Governance & Audit' },
    { key: 'automation-ai', label: 'Automation, Analytics & AI' },
    { key: 'scale', label: 'Scale & Stress Lab' },
]

export interface DemoSharedPageProps extends PageProps {
    appName?: string
    demoPersona?: DemoPersona
    demoNav?: DemoNavItem[]
}

export interface DemoRevealLogEntry {
    id: number
    order_id: number | null
    event: string
    actor_name: string
    description: string
    column: string | null
    created_at: string
}

export interface DemoTeamSummary {
    id: number
    name: string
    slug: string
    region: string
}

export interface DemoScheduledExportPreview {
    key: string
    table: string
    cron: string
    timezone: string
    format: string
    scope: string
    filename: string | null
    delivery_target: string
    next_run_at: string
}

export interface DemoFeatureItem {
    name: string
    api?: string | undefined
    description: string
}

export interface DemoFeatureGroup {
    category: string
    items: readonly DemoFeatureItem[]
}

export type DemoPageKey =
    | 'orders'
    | 'infiniteScroll'
    | 'paginatedPages'
    | 'unpaginated'
    | 'details'
    | 'teamOrders'
    | 'querying'
    | 'dataSources'
    | 'prefill'
    | 'headless'
    | 'components'
    | 'inlineEditing'
    | 'actions'
    | 'bulkWorkflows'
    | 'viewModes'
    | 'batchEditing'
    | 'savedViews'
    | 'linkedTables'
    | 'planning'
    | 'relationships'
    | 'importExport'
    | 'theming'
    | 'pluginCustomization'
    | 'ejecting'
    | 'extending'
    | 'security'
    | 'realtimeAndHooks'
    | 'extensions'
    | 'publicEmbed'
    | 'scheduledExports'
    | 'cliReference'
    | 'governance'
    | 'approvals'
    | 'audit'
    | 'collaboration'
    | 'automation'
    | 'dynamicSchema'
    | 'analytics'
    | 'aiAssistant'
    | 'aiObservability'
    | 'stressTest'
    | 'scaleWideMatrix'
    | 'scaleChaosLab'
    | 'scaleVirtualized'

export type UnpaginatedSliceSize = 500 | 1000 | 2500 | 5000

export type StressPaginationMode = 'cursor' | 'simple' | 'offset'
export type StressCountStrategy = 'capped' | 'estimated' | 'cached' | 'exact'

export interface DemoStressDatasetStats {
    ready: boolean
    seeded: boolean
    connection: 'stress'
    total_rows: number
    shipments_total: number
    shipments_active: number
    shipments_trashed: number
    legs: number
    tag_assignments: number
    customs_declarations: number
    audit_notes: number
    organizations: number
    warehouses: number
    carriers: number
    regions: number
    tag_definitions: number
    db_size_bytes: number | null
}

export interface DemoStressConfigState {
    pagination_mode: StressPaginationMode
    count_strategy: StressCountStrategy
    allowed_pagination_modes: readonly StressPaginationMode[]
    allowed_count_strategies: readonly StressCountStrategy[]
}

export interface DemoStressBenchmarkItem {
    key:
        | 'cursor_first_page'
        | 'filtered_multi_column'
        | 'prefix_reference_search'
        | 'sorted_high_value'
        | 'row_detail_hydration'
    label: string
    description: string
    duration_ms: number
    query_count: number
    rows_returned: number
}

export interface DemoStressBenchmarkReport {
    ran_at: string
    total_duration_ms: number
    total_queries: number
    benchmarks: DemoStressBenchmarkItem[]
}

export type StressPlanBadge = 'COVERING_INDEX' | 'INDEX_SEEK' | 'TEMP_BTREE' | 'FULL_SCAN'

export type StressPlanScope = 'primary' | 'relational' | 'catalog'

export interface StressTelemetryWaterfall {
    validate_ms: number
    query_ms: number
    count_ms: number
    hydrate_ms: number
    serialize_ms: number
    total_ms: number
}

export type StressExplainBinding = string | number | boolean | null

export interface StressExplainQueryEntry {
    sql: string
    bindings: StressExplainBinding[]
    time_ms: number
    plan_badge: StressPlanBadge
    plan_lines: string[]
    plan_scope: StressPlanScope
    uses_index: boolean
}

export interface StressTelemetrySnapshot {
    wall_ms: number
    sql_total_ms: number
    query_count: number
    memory_peak_mb: number
    worst_plan: StressPlanBadge
    primary_plan: StressPlanBadge
    waterfall: StressTelemetryWaterfall
    queries: StressExplainQueryEntry[]
}

export interface DemoStressExplainRequest {
    table?: 'shipments' | 'wide' | 'virtualized' | null | undefined
    pagination_mode?: StressPaginationMode | null | undefined
    count_strategy?: StressCountStrategy | null | undefined
    sort?: string | null | undefined
    direction?: 'asc' | 'desc' | null | undefined
    search?: string | null | undefined
    filters?: Record<string, unknown> | null | undefined
    tab?: string | null | undefined
    page?: number | null | undefined
    per_page?: number | null | undefined
    cursor?: string | null | undefined
}

export interface DemoStressExplainResponse {
    ok: true
    table: 'shipments' | 'wide' | 'virtualized'
    telemetry: StressTelemetrySnapshot
    meta: Record<string, unknown>
    row_count: number
}

export interface DemoStressStreamMutationsRequest {
    action: 'insert' | 'cleanup'
    count?: number | undefined
}

export interface DemoStressStreamMutationsResponse {
    ok: true
    action: 'insert' | 'cleanup'
    inserted_count: number
    deleted_count: number
    inserted_references: string[]
    active_drift_count: number
}

export type StressBurstPreset = 'cursor' | 'fanout' | 'search' | 'offset_exact' | 'wide'

export interface DemoStressChaosBurstRequest {
    preset: StressBurstPreset
    iterations?: number | undefined
}

export interface StressBurstPercentiles {
    p50: number
    p90: number
    p95: number
    p99: number
    min: number
    max: number
}

export interface StressBurstRunEntry {
    iteration: number
    wall_ms: number
    sql_total_ms: number
    query_count: number
    worst_plan: StressPlanBadge
}

export interface DemoStressChaosBurstResponse {
    ok: true
    preset: StressBurstPreset
    iterations: number
    percentiles: StressBurstPercentiles
    samples: number[]
    runs: StressBurstRunEntry[]
    sla_budget_ms: number
    sla_passed: boolean
    worst_plan: StressPlanBadge
    memory_peak_mb?: number | undefined
}

export interface StressBrowserMetrics {
    dom_nodes: number
    fps: number | null
    cls: number
    cls_supported: boolean
}

export type StressTorturePresetKey =
    | 'tuned_scale'
    | 'deep_offset'
    | 'deep_offset_68k'
    | 'relation_fanout'
    | 'adversarial_rows'

export interface StressDriftCheckRow {
    id: number
    reference_code: string
}

export interface StressDriftCheckResult {
    ran_at: string
    inserted_references: string[]
    active_drift_count: number
    offset_page1: StressDriftCheckRow[]
    offset_page2: StressDriftCheckRow[]
    offset_duplicate_ids: number[]
    cursor_page1: StressDriftCheckRow[]
    cursor_page2: StressDriftCheckRow[]
    cursor_duplicate_ids: number[]
}

export type StressRaceRequestStatus =
    | 'pending'
    | 'aborted'
    | 'applied'
    | 'stale_ignored'
    | 'error'

export interface StressRaceRequestEntry {
    sequence: number
    search_term: string
    status: StressRaceRequestStatus
    duration_ms: number | null
    rows_returned: number | null
    message: string
}

export interface StressRaceTestResult {
    ran_at: string
    total_requests: number
    aborted_count: number
    applied_count: number
    applied_sequence: number | null
    in_order: boolean
    entries: StressRaceRequestEntry[]
}

export interface StressSlaScorecardCheck {
    key: string
    label: string
    status: 'pass' | 'fail' | 'pending'
    measured: string
    target: string
}

export interface StressSlaScorecard {
    generated_at: string
    overall_status: 'pass' | 'fail' | 'partial'
    passed_count: number
    failed_count: number
    pending_count: number
    checks: StressSlaScorecardCheck[]
    browser_metrics: StressBrowserMetrics
    latest_benchmark_ms: number | null
    latest_burst_p95_ms: number | null
    worst_plan: StressPlanBadge | null
}

export interface DemoEjectionCommandRef {
    step: number
    title: string
    command: string
    description: string
}

export interface DemoEjectionReference {
    publishCommand: string
    diffCommand: string
    diffComponentExample: string
    defaultEjectedDir: string
    packageComponentsAlias: string
    viteConfigSnippet: string
    steps: DemoEjectionCommandRef[]
}

export type DemoEnterpriseEncoderMode = 'encrypted' | 'plain'

export interface DemoHookTelemetry {
    hooks_executed: string[]
    last_run_at: string | null
    last_endpoint: string | null
    before_query_filters: number
    page_row_count: number
    page_total_cents: number
    updatable_rows_in_page: number
    request_hooks: Array<{ hook: string; detail: string }>
}

export interface DemoObservabilityEvent {
    id: string
    event_type: 'TableQueryExecuted' | 'TableActionExecuted' | 'TableComponentInteracted'
    table_name: string
    table_class: string
    actor: string
    summary: string
    details: Record<string, unknown>
    occurred_at: string
}

export interface DemoCliCommandRef {
    command: string
    signature: string
    category: string
    description: string
}

export interface DemoGuardrailsConfig {
    max_execution_ms: number
    max_filter_count: number
    max_search_terms: number
    throttle: string
}

export interface DemoGeneratorExample {
    title: string
    command: string
    summary: string
    generated_snippet: string
}

export interface DemoExportAuditItem {
    id: string
    table_name: string
    actor_id: string
    format: string
    status: string
    row_count: number
    redaction_profile: string | null
    redacted_columns: string[]
    reason_code: string | null
    reason_note: string | null
    approval_status: string
    created_at: string | null
}

export interface DemoExportApprovalItem {
    id: string
    table_name: string
    owner_id: string
    status: string
    row_count: number
    format: string
    reason_code: string | null
    reason_note: string | null
    decided_by: string | null
    decision_note: string | null
    decided_at: string | null
    expires_at: string
    created_at: string | null
}

export interface DemoApprovalQueueItem {
    id: string
    chain_key: string
    subject_type: string
    subject_id: string
    status: string
    current_stage_key: string | null
    submitted_by_label: string | null
    submission_note: string | null
    stage_due_at: string | null
    steps_count: number
    latest_decision: string | null
    created_at: string | null
}

export type DemoApprovalRequestItem = DemoApprovalQueueItem

export interface DemoGovernanceTelemetry {
    export_audits: DemoExportAuditItem[]
    export_approvals: DemoExportApprovalItem[]
    approval_requests: DemoApprovalQueueItem[]
    quota_events_count: number
}

export interface DemoExportGovernanceTelemetry {
    export_audits: DemoExportAuditItem[]
    export_approvals: DemoExportApprovalItem[]
    quota_events_count: number
}

export interface DemoApprovalTelemetry {
    approval_requests: DemoApprovalQueueItem[]
}

export interface DemoCustomFieldSummary {
    id: string
    key: string
    label: string
    type: string
    storage_mode: string
    storage_target: string
    filterable: boolean
    editable: boolean
}

export type DemoCustomFieldItem = DemoCustomFieldSummary

export interface DemoFormulaSummary {
    id: string
    key: string
    label: string
    expression: string
    format: string
    sql_sortable: boolean
}

export type DemoFormulaColumnItem = DemoFormulaSummary

export interface DemoAlertRunSummary {
    id: string
    alert_name: string
    metric_key: string
    outcome: string
    value: number | null
    evaluated_at: string
}

export type DemoAlertRunItem = DemoAlertRunSummary

export interface DemoAutomationSummary {
    scheduled_exports_count: number
    alerts_count: number
    recent_alert_runs: DemoAlertRunSummary[]
}

export interface DemoDynamicSchemaSummary {
    custom_fields: DemoCustomFieldSummary[]
    formula_columns: DemoFormulaSummary[]
}

export interface DemoAiTokenUsageSummary {
    enabled: boolean
    tenant_scope: string
    user_daily_limit: number
    user_daily_used: number
    tenant_daily_limit: number
    tenant_daily_used: number
    request_count: number
    warning_threshold_percent: number | null
}

export interface DemoAiObservabilitySummary {
    telemetry_enabled: boolean
    feedback_enabled: boolean
    model_tiers: Record<string, string>
    eval_command: string
    eval_dataset_path: string
    eval_cases_count: number
}

export interface DemoAiCapabilityConfig {
    ai: TableAiSchema | null
    capabilities: Partial<TableCapabilities>
}

export interface DemoChangeHistoryFieldDiff {
    field: string
    column_label: string | null
    redacted: boolean
    redacted_label: string | null
    old_value: unknown
    new_value: unknown
}

export interface DemoChangeHistorySummaryItem {
    id: string
    subject_id: string
    event: string
    actor_label: string
    changed_fields: string[]
    changes: DemoChangeHistoryFieldDiff[]
    reason: string | null
    occurred_at: string | null
}

export type DemoChangeHistoryItem = DemoChangeHistorySummaryItem

export interface DemoFrozenSnapshotSignOffItem {
    id: string
    signer_name: string
    sign_off_role: string | null
    attestation_note: string | null
    signed_at: string | null
}

export interface DemoFrozenSnapshotSummaryItem {
    id: string
    period_label: string
    description: string | null
    status: string
    frozen_at: string | null
    row_count: number
    blob_size_bytes: number
    compression: string
    masked_mode: string
    signing_key_id: string | null
    signature_fingerprint: string | null
    created_by_name: string | null
    required_sign_offs: number
    sign_offs: DemoFrozenSnapshotSignOffItem[]
    signed_off_at: string | null
    is_permanently_locked: boolean
}

export type DemoFrozenSnapshotItem = DemoFrozenSnapshotSummaryItem

export interface DemoPiiRevealAuditItem {
    id: string
    event_type: string
    outcome: string
    column_key: string
    column_label: string | null
    actor_id: string
    actor_identifier: string | null
    reason_code: string | null
    reason_note: string | null
    ttl_seconds: number
    granted_at: string | null
    expires_at: string | null
    created_at: string | null
}

export interface DemoAuditTelemetry {
    change_history_count: number
    recent_change_history: DemoChangeHistorySummaryItem[]
    frozen_snapshots: DemoFrozenSnapshotSummaryItem[]
    pii_reveal_audits: DemoPiiRevealAuditItem[]
}

export interface DemoCollaborationTelemetry {
    comments_total: number
    comments_unresolved: number
    comment_mentions_count: number
}

export interface DemoImportProfileSummaryItem {
    id: string
    name: string
    description: string | null
    visibility: string
    match_mode: string
    is_default: boolean
    created_at: string | null
}

export interface DemoIngestionPipelineInfo {
    pipeline_key: string
    driver: string
    disk: string
    inbox: string
    processed: string
    failed: string
    patterns: string[]
    profile_id: string | null
    command: string
}

export interface DemoImportExportSummary {
    mapping_profiles: DemoImportProfileSummaryItem[]
    ingestion_pipeline: DemoIngestionPipelineInfo
}

export interface DemoAnalyticsSummary {
    seeded_documents_orders_count: number
    seeded_documents_files_count: number
}

export interface DemoFeatureChecklistProps {
    title?: string | undefined
    groups: readonly DemoFeatureGroup[]
    defaultOpen?: boolean | undefined
}

export type DemoThemeKey = 'default' | 'minimal' | 'bordered' | 'striped' | 'compact-ops'

export const DEMO_THEME_PRESETS: Record<DemoThemeKey, DataTableUiClasses> = {
    default: {},
    minimal: {},
    bordered: {
        root: 'rounded-md border-2 border-tabula-border bg-tabula-surface shadow-none',
        thead: 'border-b-2 border-tabula-border bg-tabula-surface-subtle',
        th: 'border-e border-tabula-border last:border-e-0',
        td: 'border-e border-tabula-border/80 last:border-e-0',
        tr: 'border-b border-tabula-border',
    },
    striped: {
        root: 'rounded-tabula border border-tabula-border bg-tabula-surface shadow-xs',
        thead: 'border-b border-tabula-border bg-tabula-surface-subtle',
        tr: 'even:bg-tabula-surface-subtle/60 hover:bg-tabula-accent/5',
    },
    'compact-ops': {
        root: 'rounded-md border border-tabula-border bg-tabula-surface shadow-xs',
        toolbar: 'px-3 py-2 gap-2',
        th: 'px-2.5 py-1.5 text-[11px]',
        td: 'px-2.5 py-1.5 text-xs',
        pagination: 'px-3 py-2 text-xs',
    },
}

export const DEMO_PERSONA_OPTIONS: DemoPersonaOption[] = [
    { role: 'admin', label: 'Admin', summary: 'Full access' },
    { role: 'manager', label: 'Manager', summary: 'Team ops' },
    { role: 'viewer', label: 'Viewer', summary: 'Read-only' },
    { role: 'guest', label: 'Guest', summary: 'Signed out' },
]

export const DEFAULT_DEMO_NAV: DemoNavItem[] = [
    // Group A: Core & Querying (9 items)
    {
        key: 'orders',
        group: 'core',
        label: 'Core Orders & Pagination',
        href: '/demo/orders',
        description: 'Query engine, sorting, search & transports',
        active: false,
    },
    {
        key: 'infinite-scroll',
        group: 'core',
        label: 'Infinite Scroll & Skeletons',
        href: '/demo/infinite-scroll',
        description: 'Auto-load scroll, zero-jump skeletons & pinning',
        active: false,
    },
    {
        key: 'paginated-pages',
        group: 'core',
        label: 'Paginated Pages & History',
        href: '/demo/paginated-pages',
        description: 'Offset/Cursor/Simple/Keyset & URL history modes',
        active: false,
    },
    {
        key: 'unpaginated',
        group: 'core',
        label: 'Unpaginated (All Rows)',
        href: '/demo/unpaginated',
        description: 'PaginationMode::None, zero LIMIT/OFFSET',
        active: false,
    },
    {
        key: 'details',
        group: 'core',
        label: 'Row Details & Sub-Tables',
        href: '/demo/details',
        description: 'Inline/slide-over drawers, sub-tables & modal trails',
        active: false,
    },
    {
        key: 'querying',
        group: 'core',
        label: 'Querying, Aggregates & Grouping',
        href: '/demo/querying',
        description: 'Tabs, nested ColumnGroups, QueryBuilderFilter & RowGroup',
        active: false,
    },
    {
        key: 'data-sources',
        group: 'core',
        label: 'Non-Eloquent DataSources',
        href: '/demo/data-sources',
        description: 'CollectionDataSource & QueryBuilderDataSource',
        active: false,
    },
    {
        key: 'prefill',
        group: 'core',
        label: 'Pre-Filled Tables',
        href: '/demo/prefill',
        description: 'Initial query state, filters, cohorts & draft edits',
        active: false,
    },
    {
        key: 'headless',
        group: 'core',
        label: 'Headless (@tabula/headless)',
        href: '/demo/headless',
        description: 'Unstyled composables powering custom Tailwind markup',
        active: false,
    },
    // Group B: Cells, Actions & Views (9 items)
    {
        key: 'components',
        group: 'cells-views',
        label: 'Cell Components (Display)',
        href: '/demo/components',
        description: 'Built-in read-only display cell renderers',
        active: false,
    },
    {
        key: 'inline-editing',
        group: 'cells-views',
        label: 'Inline Editing & Masked PII',
        href: '/demo/inline-editing',
        description: 'Editable cells, custom stepper, undo & reveal audits',
        active: false,
    },
    {
        key: 'actions',
        group: 'cells-views',
        label: 'Row Actions & Quick Create',
        href: '/demo/actions',
        description: '5 action primitives, conditional forms, undo & quick create',
        active: false,
    },
    {
        key: 'bulk-workflows',
        group: 'cells-views',
        label: 'Bulk Cohorts & Workflows',
        href: '/demo/bulk-workflows',
        description: 'Cohort selection, queued sweeps, bulk edit & approvals',
        active: false,
    },
    {
        key: 'view-modes',
        group: 'cells-views',
        label: 'View Modes & Charts',
        href: '/demo/view-modes',
        description: '9 view modes, charts, FilterPresets & SoftDeletes/Timestamps',
        active: false,
    },
    {
        key: 'batch-editing',
        group: 'cells-views',
        label: 'Batch Editing & Locks',
        href: '/demo/batch-editing',
        description: 'Transactional batch edits, edit locks & row pinning',
        active: false,
    },
    {
        key: 'saved-views',
        group: 'cells-views',
        label: 'Saved Views & Snapshots',
        href: '/demo/saved-views',
        description: 'ColumnSets, preset/locked views, drivers & snapshots',
        active: false,
    },
    {
        key: 'linked-tables',
        group: 'cells-views',
        label: 'Multi-Table Linked Dashboard',
        href: '/demo/linked-tables',
        description: 'Coordinated multi-table Customers + Invoices filtering',
        active: false,
    },
    {
        key: 'planning',
        group: 'cells-views',
        label: 'TreeGrid & Gantt Planning',
        href: '/demo/planning',
        description: 'Hierarchical TreeGrid rollups & resource Gantt',
        active: false,
    },
    // Group C: Relationships, Import & Export (2 items)
    {
        key: 'relationships',
        group: 'relationships-io',
        label: 'Eloquent Relationships',
        href: '/demo/relationships',
        description: 'All 12 Eloquent relationships, nested dot-notation & labels',
        active: false,
    },
    {
        key: 'import-export',
        group: 'relationships-io',
        label: 'CSV & XLSX Import / Export',
        href: '/demo/import-export',
        description: 'XLSX lookup sheets, team-scoped import, profiles & ingestion',
        active: false,
    },
    // Group D: Theming, Plugins & Extending (4 items)
    {
        key: 'theming',
        group: 'theming-dx',
        label: 'CSS Tokens & Layout Presets',
        href: '/demo/theming',
        description: 'Live theme, dark mode, RTL, density & filter layouts',
        active: false,
    },
    {
        key: 'plugin-customization',
        group: 'theming-dx',
        label: 'Plugin Customization',
        href: '/demo/plugin-customization',
        description: 'TabulaPlugin overrides, slots & custom renderers',
        active: false,
    },
    {
        key: 'ejecting',
        group: 'theming-dx',
        label: 'Composing & Ejecting',
        href: '/demo/ejecting',
        description: 'Primitive composition & Vite component ejection',
        active: false,
    },
    {
        key: 'extending',
        group: 'theming-dx',
        label: 'Extending Classes',
        href: '/demo/extending',
        description: 'Custom Table, Column, Cell, Filter, Action & View blueprints',
        active: false,
    },
    // Group E: Enterprise, Governance & Audit (10 items)
    {
        key: 'security',
        group: 'enterprise-gov',
        label: 'Policies, Guardrails & Security',
        href: '/demo/security',
        description: 'OrderPolicy RBAC, signed row keys, guardrails & idempotency',
        active: false,
    },
    {
        key: 'realtime-and-hooks',
        group: 'enterprise-gov',
        label: 'AutoColumns, Hooks & Realtime',
        href: '/demo/realtime-and-hooks',
        description: 'Database schema introspection, hooks & live observability',
        active: false,
    },
    {
        key: 'extensions',
        group: 'enterprise-gov',
        label: 'Clipboard, Row Diff & Cache',
        href: '/demo/extensions',
        description: 'One-click copy, CompareRowsAction & query cache tags',
        active: false,
    },
    {
        key: 'public-embed',
        group: 'enterprise-gov',
        label: 'Signed Public Embed',
        href: '/demo/public-embed',
        description: 'HMAC-signed tamper-proof iframe embed & CSP headers',
        active: false,
    },
    {
        key: 'scheduled-exports',
        group: 'enterprise-gov',
        label: 'Scheduled Exports',
        href: '/demo/scheduled-exports',
        description: 'Recurring cron export registry & next-run schedule preview',
        active: false,
    },
    {
        key: 'cli-reference',
        group: 'enterprise-gov',
        label: 'Artisan CLI & Generators',
        href: '/demo/cli-reference',
        description: 'All 17 Artisan commands & schema generator previews',
        active: false,
    },
    {
        key: 'governance',
        group: 'enterprise-gov',
        label: 'Export Governance & Dry-Run',
        href: '/demo/governance',
        description: 'DLP watermarks, export quotas & bulk action dry-run',
        active: false,
    },
    {
        key: 'approvals',
        group: 'enterprise-gov',
        label: 'Multi-Stage Approvals',
        href: '/demo/approvals',
        description: 'Multi-stage approval chains, SLA escalations & sign-offs',
        active: false,
    },
    {
        key: 'audit',
        group: 'enterprise-gov',
        label: 'Audit, Snapshots & Break-Glass',
        href: '/demo/audit',
        description: 'Change history, frozen period snapshots & break-glass PII',
        active: false,
    },
    {
        key: 'collaboration',
        group: 'enterprise-gov',
        label: 'Comments, Mentions & Merge',
        href: '/demo/collaboration',
        description: 'Threaded cell comments, @mentions & two-phase record merge',
        active: false,
    },
    // Group F: Automation, Analytics & AI (5 items)
    {
        key: 'automation',
        group: 'automation-ai',
        label: 'Schedules & Threshold Alerts',
        href: '/demo/automation',
        description: 'Self-service recurring reports & threshold/delta alerts',
        active: false,
    },
    {
        key: 'dynamic-schema',
        group: 'automation-ai',
        label: 'Custom Fields & Formulas',
        href: '/demo/dynamic-schema',
        description: 'Tenant custom fields, SQL formula columns & conditional rules',
        active: false,
    },
    {
        key: 'analytics',
        group: 'automation-ai',
        label: 'Attachments & Period Analytics',
        href: '/demo/analytics',
        description: 'Inline JSON file attachments & period-over-period sparklines',
        active: false,
    },
    {
        key: 'ai-assistant',
        group: 'automation-ai',
        label: 'AI Assistant',
        href: '/demo/ai-assistant',
        description: 'NL query bar, executive summary & AI command palette',
        active: false,
    },
    {
        key: 'ai-observability',
        group: 'automation-ai',
        label: 'AI Budgets & Capabilities',
        href: '/demo/ai-observability',
        description: 'Per-user/tenant token quotas, golden evals & capability schema',
        active: false,
    },
    // Group G: Scale & Stress Lab (4 items)
    {
        key: 'stress-test',
        group: 'scale',
        label: '1.05M Shipments & Plans',
        href: '/demo/stress-test',
        description: '1.05M shipments, cursor telemetry & EXPLAIN query plans',
        active: false,
    },
    {
        key: 'scale-wide-matrix',
        group: 'scale',
        label: '50-Column Wide Matrix',
        href: '/demo/scale/wide-matrix',
        description: '50-column projection & horizontal scroll benchmark',
        active: false,
    },
    {
        key: 'scale-chaos-lab',
        group: 'scale',
        label: 'Chaos, Drift & Race Lab',
        href: '/demo/scale/chaos-lab',
        description: 'Live mutation stream, cache-tag drift & stale race simulator',
        active: false,
    },
    {
        key: 'scale-virtualized',
        group: 'scale',
        label: 'Virtualized & High-Volume',
        href: '/demo/scale/virtualized',
        description: 'Virtual scroll & 1k-10k unpaginated slice performance',
        active: false,
    },
]

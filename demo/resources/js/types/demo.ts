import type { PageProps } from '@inertiajs/core'
import type { DataTableUiClasses, TableInitialPayload, TableRow, TableTransport } from '@tabula'
import type { CountStrategy, TransportMode } from '@tabula/headless'
import type { OrderCategory, OrderStatus } from '@/types/orders'
import type {
    AiAssistantShowcaseTableCells,
    AnalyticsAndIngestionOrdersTableCells,
    AuditAndCollaborationOrdersTableCells,
    AutoColumnsOrdersTableCells,
    AutomationAndSchemaOrdersTableCells,
    GovernanceApprovalsTableCells,
    GovernanceOrdersTableCells,
    PlanningWbsTableCells,
    PolicyOrdersTableCells,
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
    RelationshipsXlsxModesTableCells,
} from '@/types/tabula'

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
    pagination_mode: 'offset' | 'simple' | 'cursor'
    count_strategy: CountStrategy
    transport_mode: TransportMode
    url_history_mode: 'replace' | 'push'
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

export type DemoNavStatus = 'live' | 'upcoming'

export interface DemoNavItem {
    key: string
    label: string
    href: string
    milestone: string
    description: string
    status: DemoNavStatus
    active: boolean
}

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
    | 'components'
    | 'actions'
    | 'viewsAndIo'
    | 'detailsAndQuerying'
    | 'viewModes'
    | 'extensions'
    | 'headless'
    | 'prefill'
    | 'extending'
    | 'paginatedPages'
    | 'teamOrders'
    | 'relationships'
    | 'enterprise'
    | 'theming'
    | 'stressTest'
    | 'infiniteScroll'
    | 'unpaginated'
    | 'aiAssistant'
    | 'governance'
    | 'automationAndSchema'
    | 'planning'
    | 'auditAndCollaboration'
    | 'analyticsAndIngestion'

export type UnpaginatedTabKey = 'orders' | 'stress'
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

export type StressLabTabKey = 'shipments' | 'wide' | 'chaos' | 'virtualized'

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
    table?: 'shipments' | 'wide' | null | undefined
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
    table: 'shipments' | 'wide'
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

export type DemoPolicyPermissionKey =
    | 'viewAny'
    | 'view'
    | 'create'
    | 'update'
    | 'delete'
    | 'restore'
    | 'forceDelete'
    | 'export'
    | 'import'

export interface DemoPolicyMatrixRow {
    role: DemoPersonaRole
    label: string
    permissions: Record<DemoPolicyPermissionKey, boolean>
}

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

export interface DemoGovernanceTelemetry {
    export_audits: DemoExportAuditItem[]
    export_approvals: DemoExportApprovalItem[]
    approval_requests: DemoApprovalQueueItem[]
    quota_events_count: number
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

export interface DemoFormulaSummary {
    id: string
    key: string
    label: string
    expression: string
    format: string
    sql_sortable: boolean
}

export interface DemoAlertRunSummary {
    id: string
    alert_name: string
    metric_key: string
    outcome: string
    value: number | null
    evaluated_at: string
}

export interface DemoAutomationAndSchemaSummary {
    custom_fields: DemoCustomFieldSummary[]
    formula_columns: DemoFormulaSummary[]
    scheduled_exports_count: number
    alerts_count: number
    recent_alert_runs: DemoAlertRunSummary[]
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

export interface DemoAuditCollaborationTelemetry {
    change_history_count: number
    recent_change_history: DemoChangeHistorySummaryItem[]
    frozen_snapshots: DemoFrozenSnapshotSummaryItem[]
    pii_reveal_audits: DemoPiiRevealAuditItem[]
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

export interface DemoAnalyticsAndIngestionSummary {
    seeded_documents_orders_count: number
    seeded_documents_files_count: number
    mapping_profiles: DemoImportProfileSummaryItem[]
    ingestion_pipeline: DemoIngestionPipelineInfo
}

export interface GovernancePageProps {
    governanceOrdersTable: TableInitialPayload<TabulaCellRecord<GovernanceOrdersTableCells>>
    governanceApprovalsTable: TableInitialPayload<TabulaCellRecord<GovernanceApprovalsTableCells>>
    governanceTelemetry: DemoGovernanceTelemetry
    transport?: TableTransport<TableRow<TabulaCellRecord<GovernanceOrdersTableCells>>> | undefined
    approvalsTransport?: TableTransport<TableRow<TabulaCellRecord<GovernanceApprovalsTableCells>>> | undefined
}

export interface AutomationAndSchemaPageProps {
    automationAndSchemaTable: TableInitialPayload<TabulaCellRecord<AutomationAndSchemaOrdersTableCells>>
    schemaSummary: DemoAutomationAndSchemaSummary
    transport?: TableTransport<TableRow<TabulaCellRecord<AutomationAndSchemaOrdersTableCells>>> | undefined
}

export interface PlanningPageProps {
    planningWbsTable: TableInitialPayload<TabulaCellRecord<PlanningWbsTableCells>>
    transport?: TableTransport<TableRow<TabulaCellRecord<PlanningWbsTableCells>>> | undefined
}

export interface AuditAndCollaborationPageProps {
    auditCollaborationTable: TableInitialPayload<TabulaCellRecord<AuditAndCollaborationOrdersTableCells>>
    auditCollaborationTelemetry: DemoAuditCollaborationTelemetry
    transport?: TableTransport<TableRow<TabulaCellRecord<AuditAndCollaborationOrdersTableCells>>> | undefined
}

export interface AnalyticsAndIngestionPageProps {
    analyticsIngestionTable: TableInitialPayload<TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>>
    analyticsSummary: DemoAnalyticsAndIngestionSummary
    transport?: TableTransport<TableRow<TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>>> | undefined
}

export interface DemoEnterprisePageProps {
    policyTable: TableInitialPayload<TabulaCellRecord<PolicyOrdersTableCells>>
    autoColumnsTable: TableInitialPayload<TabulaCellRecord<AutoColumnsOrdersTableCells>>
    encoderMode?: DemoEnterpriseEncoderMode | undefined
    guardrailsConfig?: DemoGuardrailsConfig | undefined
    hookTelemetry?: DemoHookTelemetry | undefined
    policyMatrix?: DemoPolicyMatrixRow[] | undefined
    recentEvents?: DemoObservabilityEvent[] | undefined
    cliCommands?: DemoCliCommandRef[] | undefined
    generatorExamples?: DemoGeneratorExample[] | undefined
    transport?: TableTransport<TableRow<TabulaCellRecord<PolicyOrdersTableCells>>> | undefined
    autoColumnsTransport?: TableTransport<TableRow<TabulaCellRecord<AutoColumnsOrdersTableCells>>> | undefined
}

export interface DemoRelationshipsPageProps {
    relationshipsOrdersTable: TableInitialPayload<TabulaCellRecord<RelationshipsOrdersTableCells>>
    notesTable?: TableInitialPayload<TabulaCellRecord<RelationshipsNotesTableCells>> | undefined
    labelsTable?: TableInitialPayload<TabulaCellRecord<RelationshipsLabelsTableCells>> | undefined
    nestedProductsTable?: TableInitialPayload<TabulaCellRecord<RelationshipsNestedProductsTableCells>> | undefined
    relationshipsNotesTable?: TableInitialPayload<TabulaCellRecord<RelationshipsNotesTableCells>> | undefined
    relationshipsLabelsTable?: TableInitialPayload<TabulaCellRecord<RelationshipsLabelsTableCells>> | undefined
    relationshipsNestedProductsTable?: TableInitialPayload<TabulaCellRecord<RelationshipsNestedProductsTableCells>> | undefined
    relationshipsXlsxModesTable?: TableInitialPayload<TabulaCellRecord<RelationshipsXlsxModesTableCells>> | undefined
    transport?: TableTransport<any> | undefined
}

export interface DemoAiAssistantPageProps {
    aiAssistantTable: TableInitialPayload<TabulaCellRecord<AiAssistantShowcaseTableCells>>
    aiTokenUsageSummary?: DemoAiTokenUsageSummary | undefined
    aiObservabilitySummary?: DemoAiObservabilitySummary | undefined
    transport?: TableTransport<TableRow<TabulaCellRecord<AiAssistantShowcaseTableCells>>> | undefined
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
    {
        key: 'orders',
        label: 'Core Orders',
        href: '/demo/orders',
        milestone: 'M1',
        description: 'Query Engine, Pagination & Transports',
        status: 'live',
        active: false,
    },
    {
        key: 'components',
        label: 'Cell Components',
        href: '/demo/components',
        milestone: 'M2',
        description: '24 Built-in Cells & Custom Stepper',
        status: 'live',
        active: false,
    },
    {
        key: 'actions',
        label: 'Actions & Bulk',
        href: '/demo/actions',
        milestone: 'M2',
        description: 'Action Primitives, Cohorts & Precognition',
        status: 'live',
        active: false,
    },
    {
        key: 'views-and-io',
        label: 'Views & I/O',
        href: '/demo/views-and-io',
        milestone: 'M3',
        description: 'Saved Views, Multi-Table & CSV/XLSX',
        status: 'live',
        active: false,
    },
    {
        key: 'details-and-querying',
        label: 'Details & Sub-Tables',
        href: '/demo/details-and-querying',
        milestone: 'M4',
        description: 'Drawers, Scope Chains & Aggregates',
        status: 'live',
        active: false,
    },
    {
        key: 'view-modes',
        label: 'View Modes & UX',
        href: '/demo/view-modes',
        milestone: 'M5',
        description: 'Kanban, Calendar, Maps & Batch Edit',
        status: 'live',
        active: false,
    },
    {
        key: 'extensions',
        label: 'Extensions (v2)',
        href: '/demo/extensions',
        milestone: 'M6',
        description: 'Public Embeds, Caching & Diff Modal',
        status: 'live',
        active: false,
    },
    {
        key: 'headless',
        label: 'Headless Markup',
        href: '/demo/headless',
        milestone: 'M1',
        description: 'Pure @tabula/headless Custom UI',
        status: 'live',
        active: false,
    },
    {
        key: 'prefill',
        label: 'Pre-Filled Tables',
        href: '/demo/prefill',
        milestone: 'M7',
        description: 'Query State, Rows, Cohorts & Draft Edits',
        status: 'live',
        active: false,
    },
    {
        key: 'paginated-pages',
        label: 'Paginated Pages',
        href: '/demo/paginated-pages',
        milestone: 'M1',
        description: 'Separate Pages per Pagination & History',
        status: 'live',
        active: false,
    },
    {
        key: 'extending',
        label: 'Extending Classes',
        href: '/demo/extending',
        milestone: 'M8',
        description: 'Custom Tables, Columns, Cells, Filters, Actions & Views',
        status: 'live',
        active: false,
    },
    {
        key: 'relationships',
        label: 'Relationships',
        href: '/demo/relationships',
        milestone: 'M8',
        description: 'All 12 Eloquent Relationships, XLSX Lookups & Import',
        status: 'live',
        active: false,
    },
    {
        key: 'enterprise',
        label: 'Enterprise & Policy',
        href: '/demo/enterprise',
        milestone: 'M9',
        description: 'Policies, Guardrails, AutoColumns, Observability & CLI',
        status: 'live',
        active: false,
    },
    {
        key: 'theming',
        label: 'Components & Theming',
        href: '/demo/theming',
        milestone: 'M10',
        description: 'Design Tokens, TabulaPlugin, Primitives, Slots & Ejection',
        status: 'live',
        active: false,
    },
    {
        key: 'stress-test',
        label: '1M+ Stress Test',
        href: '/demo/stress-test',
        milestone: 'Scale',
        description: '1.05M Shipments, 5.35M Total Rows & Cursor Telemetry',
        status: 'live',
        active: false,
    },
    {
        key: 'infinite-scroll',
        label: 'Infinite Scroll & Pinning',
        href: '/demo/infinite-scroll',
        milestone: 'M11',
        description: 'Auto-Load Scroll, Zero-Jump Skeletons & Multi-Pin',
        status: 'live',
        active: false,
    },
    {
        key: 'unpaginated',
        label: 'All Rows (No Pagination)',
        href: '/demo/unpaginated',
        milestone: 'M12',
        description: 'PaginationMode::None, Zero LIMIT/OFFSET & Slice Scaling',
        status: 'live',
        active: false,
    },
    {
        key: 'ai-assistant',
        label: 'AI Assistant',
        href: '/demo/ai-assistant',
        milestone: 'AI',
        description: 'NL Query, Executive Summary, Import Assist & Command Palette',
        status: 'live',
        active: false,
    },
    {
        key: 'governance',
        label: 'Governance & Approvals',
        href: '/demo/governance',
        milestone: 'GOV',
        description: 'Export DLP Governance, Bulk Dry-Run Impact & Multi-Stage Approvals',
        status: 'live',
        active: false,
    },
    {
        key: 'automation-and-schema',
        label: 'Automation & Schema',
        href: '/demo/automation-and-schema',
        milestone: 'AUTO',
        description: 'Self-Service Schedules, Threshold Alerts, Formatting & Custom Schema',
        status: 'live',
        active: false,
    },
    {
        key: 'planning',
        label: 'TreeGrid & Gantt',
        href: '/demo/planning',
        milestone: 'PLAN',
        description: 'Hierarchical TreeGrid Rollups & Interactive Resource Gantt Planning',
        status: 'live',
        active: false,
    },
    {
        key: 'audit-and-collaboration',
        label: 'Audit & Collaboration',
        href: '/demo/audit-and-collaboration',
        milestone: 'AUDIT',
        description: 'Change History, Frozen Snapshots, Break-Glass PII, Comments & Record Merge',
        status: 'live',
        active: false,
    },
    {
        key: 'analytics-and-ingestion',
        label: 'Analytics & Ingestion',
        href: '/demo/analytics-and-ingestion',
        milestone: 'DATA',
        description: 'Inline Attachments, Period Comparison Overlay & Saved Import Pipelines',
        status: 'live',
        active: false,
    },
]

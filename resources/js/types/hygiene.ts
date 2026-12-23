export type HygieneRuleType =
    | 'missing_required'
    | 'stale_status'
    | 'invalid_format'
    | 'outlier_range'
    | 'broken_relation'
    | 'custom'

export type HygieneSeverity = 'info' | 'warning' | 'error'

export type HygieneTab = 'all' | 'issues' | 'duplicates'

export type HygieneScanScope = 'all' | 'issues' | 'duplicates'

export type HygieneScanStatus = 'queued' | 'running' | 'completed' | 'failed'

export interface TableHygieneRuleSchema {
    key: string
    label: string
    type: HygieneRuleType
    severity: HygieneSeverity
    column: string | null
}

export interface TableHygieneSchema {
    enabled: boolean
    duplicate_detection: boolean
    show_row_badges: boolean
    can_scan: boolean
    can_dismiss_duplicates: boolean
    merge_action_key: string | null
    max_cluster_size: number
    rules: readonly TableHygieneRuleSchema[]
}

export interface TableHygieneSummaryPayload {
    issues_count: number
    errors_count: number
    warnings_count: number
    info_count: number
    duplicate_clusters_count: number
    duplicate_rows_count: number
    scanned_rows: number
    truncated: boolean
    last_scanned_at: string | null
    stale: boolean
}

export interface TableRowHygieneIssue {
    rule_key: string
    label: string
    severity: HygieneSeverity
    column: string | null
    message: string
    fix_action: string | null
    fix_inline_column: string | null
}

export interface TableRowHygieneMeta {
    severity: HygieneSeverity
    issue_count: number
    duplicate_cluster_key?: string | null | undefined
    issues: readonly TableRowHygieneIssue[]
}

export interface HygieneRuleSummaryItem extends TableHygieneRuleSchema {
    issue_count: number
}

export interface HygieneIssueItem {
    row_key: string
    row_version: string | null
    display_label: string
    rule_key: string
    rule_label: string
    severity: HygieneSeverity
    column: string | null
    message: string
    fix_action: string | null
    fix_inline_column: string | null
}

export interface HygieneIssuesPagePayload {
    data: readonly HygieneIssueItem[]
    current_page: number
    per_page: number
    total: number
    has_more: boolean
}

export interface DuplicateClusterMatchedRule {
    key: string
    label: string
    score: number
}

export interface DuplicateClusterMember {
    _key: string
    _version: string | null
    display_label: string
    preview: Record<string, unknown>
}

export interface DuplicateClusterItem {
    cluster_key: string
    score: number
    matched_rules: readonly DuplicateClusterMatchedRule[]
    dismissed: boolean
    dismissed_at: string | null
    can_merge: boolean
    merge_action_key: string | null
    members: readonly DuplicateClusterMember[]
}

export interface TableHygieneListParams {
    tab?: HygieneTab | undefined
    severity?: HygieneSeverity | undefined
    rule?: string | undefined
    include_dismissed?: boolean | undefined
    page?: number | undefined
    per_page?: number | undefined
}

export interface TableHygieneListResponse {
    ok: true
    summary: TableHygieneSummaryPayload
    rules: readonly HygieneRuleSummaryItem[]
    issues: HygieneIssuesPagePayload
    clusters: readonly DuplicateClusterItem[]
}

export interface TableHygieneScanSyncResponse {
    ok: true
    mode: 'sync'
    summary: TableHygieneSummaryPayload
}

export interface TableHygieneScanQueuedResponse {
    ok: true
    mode: 'queued'
    scan_id: string
    status_url: string
}

export type TableHygieneScanResponse =
    | TableHygieneScanSyncResponse
    | TableHygieneScanQueuedResponse

export interface TableHygieneScanStatusResponse {
    scan_id: string
    status: HygieneScanStatus
    processed_rows: number
    total_rows: number
    summary: TableHygieneSummaryPayload | null
    error: string | null
}

export interface TableHygieneDismissResponse {
    ok: true
    cluster_key: string
    dismissed: true
    dismissed_at: string
}

export interface TableHygieneRestoreResponse {
    ok: true
    cluster_key: string
    dismissed: false
}

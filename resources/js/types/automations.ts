import type { SavedViewStateSchema } from './wire'

export type ScheduleCadencePreset = 'hourly' | 'daily' | 'weekdays' | 'weekly' | 'monthly'

export interface ScheduleCadenceConfig {
    preset: ScheduleCadencePreset
    hour?: number | null | undefined
    minute: number
    day_of_week?: number | null | undefined
    day_of_month?: number | null | undefined
}

export interface DeliveryChannelTargetOption {
    key: string
    label: string
}

export interface DeliveryChannelSchema {
    key: string
    label: string
    target_mode: 'self_only' | 'emails' | 'select_targets' | 'users_or_emails'
    targets?: DeliveryChannelTargetOption[] | undefined
    placeholder?: string | null | undefined
}

export interface ScheduledReportsSchema {
    presets: ScheduleCadencePreset[]
    allow_custom_time: boolean
    allow_column_selection: boolean
    allow_team_recipients: boolean
    allow_run_now: boolean
    allowed_recipient_domains: string[]
    max_per_user: number
    max_recipients: number
    min_interval_minutes: number
    formats: Array<{ key: string; label: string }>
    channels: DeliveryChannelSchema[]
    default_timezone: string
}

export type AutomationStatus = 'active' | 'paused_user' | 'paused_unauthorized' | 'paused_failed'

export interface ScheduledReportRecordSchema {
    id: string
    name: string
    saved_view_id: string | null
    saved_view_name: string | null
    state: SavedViewStateSchema
    format: string
    columns: string[]
    cadence: ScheduleCadenceConfig
    timezone: string
    channel: string
    recipients: string[]
    is_enabled: boolean
    status: AutomationStatus
    paused_reason: string | null
    last_run_at: string | null
    last_status: 'completed' | 'failed' | null
    last_error: string | null
    next_run_at: string | null
    created_at: string
    updated_at: string
}

export type AlertOperator =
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

export interface AlertMetricSchema {
    key: string
    label: string
    aggregate: 'count' | 'sum' | 'avg' | 'min' | 'max' | 'custom'
    column: string | null
    format?:
        | {
              type: 'number' | 'money' | 'percent'
              currency?: string | undefined
              divisor?: number | undefined
          }
        | null
        | undefined
}

export interface TableAlertsSchema {
    metrics: AlertMetricSchema[]
    operators: AlertOperator[]
    presets: ScheduleCadencePreset[]
    allow_delta_conditions: boolean
    allow_recovery_notification: boolean
    allow_team_recipients: boolean
    allowed_recipient_domains: string[]
    default_cooldown_minutes: number
    min_cooldown_minutes: number
    max_per_user: number
    max_recipients: number
    min_interval_minutes: number
    channels: DeliveryChannelSchema[]
    default_timezone: string
}

export interface AlertConditionInput {
    metric: string
    operator: AlertOperator
    threshold: number
    only_on_state_change: boolean
    notify_on_recovery?: boolean | undefined
    cooldown_minutes: number
}

export interface TestAlertConditionInput {
    metric: string
    operator: AlertOperator
    threshold: number
    only_on_state_change?: boolean | undefined
    notify_on_recovery?: boolean | undefined
    cooldown_minutes?: number | undefined
}

export type AlertRunOutcome =
    | 'ok'
    | 'triggered'
    | 'resolved'
    | 'baseline'
    | 'suppressed_cooldown'
    | 'suppressed_unchanged'
    | 'failed'
    | 'paused_unauthorized'

export interface AlertRunSchema {
    id: string
    outcome: AlertRunOutcome
    value: number | null
    previous_value: number | null
    error: string | null
    evaluated_at: string
}

export interface TableAlertRecordSchema {
    id: string
    name: string
    saved_view_id: string | null
    saved_view_name: string | null
    state: SavedViewStateSchema
    condition: AlertConditionInput
    cadence: ScheduleCadenceConfig
    timezone: string
    channel: string
    recipients: string[]
    is_enabled: boolean
    status: AutomationStatus
    paused_reason: string | null
    is_in_alert_state: boolean
    last_value: number | null
    last_evaluated_at: string | null
    last_triggered_at: string | null
    next_run_at: string | null
    recent_runs?: AlertRunSchema[] | undefined
    created_at: string
    updated_at: string
}

export interface TestAlertResult {
    ok: true
    metric: string
    current_value: number | null
    formatted_value: string | null
    would_trigger: boolean
    requires_baseline: boolean
}

export interface AutomationQuota {
    used: number
    max: number
}

export interface CreateScheduleInput {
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

export interface UpdateScheduleInput {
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

export interface CreateAlertInput {
    name: string
    saved_view_id?: string | null | undefined
    state: SavedViewStateSchema
    condition: AlertConditionInput
    cadence: ScheduleCadenceConfig
    timezone: string
    channel: string
    recipients?: string[] | undefined
}

export interface UpdateAlertInput {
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

export interface TestAlertInput {
    saved_view_id?: string | null | undefined
    state: SavedViewStateSchema
    condition: TestAlertConditionInput
}

export interface ListSchedulesResponse {
    ok: true
    schedules: ScheduledReportRecordSchema[]
    quota: AutomationQuota
}

export interface ScheduleMutationResponse {
    ok: true
    schedule: ScheduledReportRecordSchema
}

export interface DeleteAutomationResponse {
    ok: true
    deleted_id: string
}

export interface RunScheduleNowResponse {
    ok: true
    export_id: string
    queued: true
}

export interface ListAlertsResponse {
    ok: true
    alerts: TableAlertRecordSchema[]
    quota: AutomationQuota
}

export interface AlertMutationResponse {
    ok: true
    alert: TableAlertRecordSchema
}

export interface RowTriggerTestInput {
    trigger_key: string
    row_key: string
}

export interface RowTriggerTestActionPreview {
    type: 'assign_column' | 'run_action' | 'escalate_approval' | 'deliver' | (string & {})
    summary: string
}

export interface RowTriggerTestResult {
    ok: true
    trigger_key: string
    row_key: string
    matched: boolean
    blocked_reason: string | null
    would_execute: RowTriggerTestActionPreview[]
}

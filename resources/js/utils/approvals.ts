import type {
    ActionPartialFailureItem,
    ActionPartialFailureMeta,
    ActionResult,
    ApprovalRequestStatus,
    ApprovalStageState,
    ApprovalStatusCellValue,
    ApprovalTrailSectionData,
    ApprovalTrailStageItem,
    ApprovalTrailStepItem,
    RowDetailSection,
} from '../types/wire'
import { isPlainRecord } from './guards'
import { isSemanticTone } from './styles'

const REQUEST_STATUSES = new Set<ApprovalRequestStatus>([
    'pending',
    'approved',
    'rejected',
    'cancelled',
])

const STAGE_STATES = new Set<ApprovalStageState>([
    'approved',
    'rejected',
    'active',
    'pending',
    'skipped',
])

const STEP_DECISIONS = new Set<ApprovalTrailStepItem['decision']>([
    'submit',
    'withdraw',
    'approve',
    'reject',
    'return',
    'skip',
])

function isApprovalRequestStatus(value: unknown): value is ApprovalRequestStatus {
    return typeof value === 'string' && REQUEST_STATUSES.has(value as ApprovalRequestStatus)
}

function isApprovalStageState(value: unknown): value is ApprovalStageState {
    return typeof value === 'string' && STAGE_STATES.has(value as ApprovalStageState)
}

function isApprovalDecision(value: unknown): value is ApprovalTrailStepItem['decision'] {
    return (
        typeof value === 'string' &&
        STEP_DECISIONS.has(value as ApprovalTrailStepItem['decision'])
    )
}

function toNullableString(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null
}

function toNonNegativeInt(value: unknown, fallback = 0): number {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0
        ? Math.floor(value)
        : fallback
}

function formatCompactDuration(totalSeconds: number): string {
    const secs = Math.max(0, Math.floor(totalSeconds))
    if (secs < 60) {
        return '<1m'
    }
    const days = Math.floor(secs / 86400)
    const hours = Math.floor((secs % 86400) / 3600)
    const minutes = Math.floor((secs % 3600) / 60)
    if (days > 0) {
        return hours > 0 ? `${days}d ${hours}h` : `${days}d`
    }
    if (hours > 0) {
        return minutes > 0 ? `${hours}h ${minutes}m` : `${hours}h`
    }
    return `${minutes}m`
}

/**
 * Type guard verifying whether an arbitrary cell `value` or `rowProps` object conforms
 * to `ApprovalStatusCellValue`.
 */
export function isApprovalStatusCellValue(value: unknown): value is ApprovalStatusCellValue {
    if (!isPlainRecord(value)) {
        return false
    }
    return (
        isApprovalRequestStatus(value['status']) &&
        typeof value['total_stages'] === 'number' &&
        typeof value['stage_index'] === 'number' &&
        isSemanticTone(value['tone'])
    )
}

/**
 * Formats an approval status cell value into a concise human-readable progress string.
 */
export function formatApprovalProgress(
    value: Pick<
        ApprovalStatusCellValue,
        'status' | 'current_stage_label' | 'stage_index' | 'total_stages'
    >,
): string {
    if (value.status === 'approved') {
        return value.total_stages > 0 && value.stage_index > 0
            ? `Approved (${value.stage_index}/${value.total_stages})`
            : 'Approved'
    }
    if (value.status === 'rejected') {
        return value.current_stage_label ? `Rejected · ${value.current_stage_label}` : 'Rejected'
    }
    if (value.status === 'cancelled') {
        return 'Cancelled'
    }

    const hasStepCounts = value.total_stages > 0 && value.stage_index > 0
    if (hasStepCounts && value.current_stage_label) {
        return `Stage ${value.stage_index}/${value.total_stages} · ${value.current_stage_label}`
    }
    if (hasStepCounts) {
        return `Stage ${value.stage_index}/${value.total_stages}`
    }
    return value.current_stage_label || 'Pending'
}

export interface FormatSlaRemainingOptions {
    isOverdue?: boolean | undefined
    overdueSeconds?: number | undefined
    now?: Date | undefined
}

/**
 * Formats an SLA deadline or overdue payload into a concise badge label (e.g. `'Due in 6h'`, `'Overdue 4h'`),
 * returning `null` when no SLA deadline is configured and the item is not overdue.
 */
export function formatSlaRemaining(
    target:
        | string
        | null
        | undefined
        | Pick<ApprovalStatusCellValue, 'due_at' | 'is_overdue' | 'overdue_seconds'>,
    options: FormatSlaRemainingOptions = {},
): string | null {
    const dueAt =
        typeof target === 'string' || target === null || target === undefined
            ? target
            : target.due_at
    const isOverdue = options.isOverdue ?? (isPlainRecord(target) ? target.is_overdue : undefined)
    const overdueSeconds =
        options.overdueSeconds ?? (isPlainRecord(target) ? target.overdue_seconds : undefined)

    if (isOverdue === true) {
        if (typeof overdueSeconds === 'number' && Number.isFinite(overdueSeconds) && overdueSeconds > 0) {
            return `Overdue ${formatCompactDuration(overdueSeconds)}`
        }
        if (typeof dueAt === 'string' && dueAt.trim() !== '') {
            const dueMs = Date.parse(dueAt)
            if (Number.isFinite(dueMs)) {
                const elapsed = Math.round(((options.now ?? new Date()).getTime() - dueMs) / 1000)
                if (elapsed > 0) {
                    return `Overdue ${formatCompactDuration(elapsed)}`
                }
            }
        }
        return 'Overdue'
    }

    if (typeof dueAt !== 'string' || dueAt.trim() === '') {
        return null
    }

    const dueMs = Date.parse(dueAt)
    if (!Number.isFinite(dueMs)) {
        return null
    }

    const diffSeconds = Math.round((dueMs - (options.now ?? new Date()).getTime()) / 1000)
    if (diffSeconds < 0) {
        return `Overdue ${formatCompactDuration(Math.abs(diffSeconds))}`
    }
    if (diffSeconds === 0) {
        return 'Due now'
    }
    return `Due in ${formatCompactDuration(diffSeconds)}`
}

function normalizeTrailStage(raw: unknown): ApprovalTrailStageItem | null {
    if (!isPlainRecord(raw)) {
        return null
    }
    const key = raw['key']
    const label = raw['label']
    const state = raw['state']
    if (typeof key !== 'string' || key === '' || typeof label !== 'string' || !isApprovalStageState(state)) {
        return null
    }
    return {
        key,
        label,
        state,
        quorum_current: toNonNegativeInt(raw['quorum_current'], 0),
        quorum_required: Math.max(1, toNonNegativeInt(raw['quorum_required'], 1)),
        started_at: toNullableString(raw['started_at']),
        due_at: toNullableString(raw['due_at']),
        completed_at: toNullableString(raw['completed_at']),
        is_overdue: raw['is_overdue'] === true,
        overdue_seconds: toNonNegativeInt(raw['overdue_seconds'], 0),
        can_act: raw['can_act'] === true,
    }
}

function normalizeTrailStep(raw: unknown): ApprovalTrailStepItem | null {
    if (!isPlainRecord(raw)) {
        return null
    }
    const id = raw['id']
    const stageKey = raw['stage_key']
    const stageLabel = raw['stage_label']
    const decision = raw['decision']
    const decidedAt = raw['decided_at']
    if (
        typeof id !== 'string' ||
        id === '' ||
        typeof stageKey !== 'string' ||
        typeof stageLabel !== 'string' ||
        !isApprovalDecision(decision) ||
        typeof decidedAt !== 'string'
    ) {
        return null
    }
    return {
        id,
        submission_attempt: Math.max(1, toNonNegativeInt(raw['submission_attempt'], 1)),
        stage_key: stageKey,
        stage_label: stageLabel,
        stage_attempt: Math.max(1, toNonNegativeInt(raw['stage_attempt'], 1)),
        decision,
        actor_label: typeof raw['actor_label'] === 'string' ? raw['actor_label'] : 'System',
        delegated_from_label: toNullableString(raw['delegated_from_label']),
        is_break_glass: raw['is_break_glass'] === true,
        break_glass_reason: toNullableString(raw['break_glass_reason']),
        comment: toNullableString(raw['comment']),
        decided_at: decidedAt,
    }
}

/**
 * Safely extracts and validates `ApprovalTrailSectionData` from a `RowDetailSection` (or raw section data).
 */
export function extractApprovalTrailData(
    input: RowDetailSection | Record<string, unknown> | null | undefined,
): ApprovalTrailSectionData | null {
    if (!isPlainRecord(input)) {
        return null
    }

    let source: Record<string, unknown>
    if ('type' in input && 'data' in input) {
        if (input['type'] !== 'approval_trail' || !isPlainRecord(input['data'])) {
            return null
        }
        source = input['data']
    } else {
        source = input
    }

    const chainKey = source['chain_key']
    const status = source['status']
    if (typeof chainKey !== 'string' || chainKey === '' || !isApprovalRequestStatus(status)) {
        return null
    }

    const rawStages = Array.isArray(source['stages']) ? source['stages'] : []
    const rawSteps = Array.isArray(source['steps']) ? source['steps'] : []
    const stages = rawStages
        .map(normalizeTrailStage)
        .filter((stage): stage is ApprovalTrailStageItem => stage !== null)
    const steps = rawSteps
        .map(normalizeTrailStep)
        .filter((step): step is ApprovalTrailStepItem => step !== null)

    const rawMaker = source['maker_checker']
    const makerChecker = isPlainRecord(rawMaker)
        ? {
              blocked: rawMaker['blocked'] === true,
              can_break_glass: rawMaker['can_break_glass'] === true,
              reason: toNullableString(rawMaker['reason']),
          }
        : rawMaker === null
          ? null
          : undefined

    return {
        chain_key: chainKey,
        status,
        submission_attempt: Math.max(1, toNonNegativeInt(source['submission_attempt'], 1)),
        ...(source['submitted_by_label'] !== undefined
            ? { submitted_by_label: toNullableString(source['submitted_by_label']) }
            : {}),
        ...(source['submitted_at'] !== undefined
            ? { submitted_at: toNullableString(source['submitted_at']) }
            : {}),
        ...(source['submission_note'] !== undefined
            ? { submission_note: toNullableString(source['submission_note']) }
            : {}),
        ...(source['external_driver'] !== undefined
            ? { external_driver: toNullableString(source['external_driver']) }
            : {}),
        ...(source['external_reference_id'] !== undefined
            ? { external_reference_id: toNullableString(source['external_reference_id']) }
            : {}),
        ...(source['external_reference_url'] !== undefined
            ? { external_reference_url: toNullableString(source['external_reference_url']) }
            : {}),
        current_stage_key: toNullableString(source['current_stage_key']),
        show_pending_stages: source['show_pending_stages'] !== false,
        show_sla: source['show_sla'] !== false,
        stages,
        steps,
        ...(makerChecker !== undefined ? { maker_checker: makerChecker } : {}),
    }
}

/**
 * Safely extracts structured bulk partial-failure metadata from an `ActionResult` or its `meta` record.
 */
export function extractPartialFailures(
    input: Pick<ActionResult, 'meta'> | Record<string, unknown> | null | undefined,
): ActionPartialFailureMeta | null {
    if (!isPlainRecord(input)) {
        return null
    }

    const meta: Record<string, unknown> =
        'meta' in input && isPlainRecord(input['meta'])
            ? input['meta']
            : (input as Record<string, unknown>)
    const rawItems = meta['partial_failures']
    if (!Array.isArray(rawItems) || rawItems.length === 0) {
        return null
    }

    const partialFailures: ActionPartialFailureItem[] = []
    for (const entry of rawItems) {
        if (!isPlainRecord(entry)) {
            continue
        }
        const rowKey = entry['row_key']
        const message = entry['message']
        if (typeof rowKey !== 'string' || rowKey === '' || typeof message !== 'string') {
            continue
        }
        const code =
            typeof entry['code'] === 'string' && entry['code'] !== '' ? entry['code'] : 'conflict'
        const label = entry['label']
        partialFailures.push({
            row_key: rowKey,
            ...(label !== undefined ? { label: toNullableString(label) } : {}),
            code,
            message,
        })
    }

    if (partialFailures.length === 0) {
        return null
    }

    const failedCount = Math.max(
        partialFailures.length,
        toNonNegativeInt(meta['failed_count'], partialFailures.length),
    )
    const succeededCount = toNonNegativeInt(meta['succeeded_count'], 0)
    const totalCount = Math.max(
        succeededCount + failedCount,
        toNonNegativeInt(meta['total_count'], succeededCount + failedCount),
    )
    const truncatedCount = toNonNegativeInt(meta['truncated_failure_count'], 0)

    return {
        succeeded_count: succeededCount,
        failed_count: failedCount,
        total_count: totalCount,
        partial_failures: partialFailures,
        ...(truncatedCount > 0 ? { truncated_failure_count: truncatedCount } : {}),
    }
}

import type { TableDebugTelemetry } from '@tabula'
import type {
    DemoStressBenchmarkItem,
    DemoStressBenchmarkReport,
    DemoStressChaosBurstResponse,
    DemoStressConfigState,
    DemoStressExplainResponse,
    DemoStressStreamMutationsResponse,
    StressBrowserMetrics,
    StressBurstPercentiles,
    StressBurstPreset,
    StressBurstRunEntry,
    StressDriftCheckResult,
    StressExplainBinding,
    StressExplainQueryEntry,
    StressPlanBadge,
    StressPlanScope,
    StressRaceTestResult,
    StressSlaScorecard,
    StressSlaScorecardCheck,
    StressTelemetrySnapshot,
    StressTelemetryWaterfall,
} from '@/types/demo'

const NUMBER_FORMATTER = new Intl.NumberFormat('en-US')

const PLAN_BADGES: ReadonlySet<string> = new Set([
    'COVERING_INDEX',
    'INDEX_SEEK',
    'TEMP_BTREE',
    'FULL_SCAN',
])

const PLAN_SCOPES: ReadonlySet<string> = new Set(['primary', 'relational', 'catalog'])

const BURST_PRESETS: ReadonlySet<string> = new Set([
    'cursor',
    'fanout',
    'search',
    'offset_exact',
    'wide',
])

export interface StressPlanBadgeMeta {
    label: string
    shortLabel: string
    description: string
    badgeClass: string
    dotClass: string
}

export const PLAN_BADGE_META: Record<StressPlanBadge, StressPlanBadgeMeta> = {
    COVERING_INDEX: {
        label: 'COVERING_INDEX',
        shortLabel: 'Covering Index',
        description: 'Satisfied directly from B-Tree index pages without table heap lookup.',
        badgeClass: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        dotClass: 'bg-emerald-600',
    },
    INDEX_SEEK: {
        label: 'INDEX_SEEK',
        shortLabel: 'Index Seek',
        description: 'Indexed O(log N) B-Tree search avoiding full table scans.',
        badgeClass: 'bg-green-50 text-green-800 ring-green-200',
        dotClass: 'bg-green-600',
    },
    TEMP_BTREE: {
        label: 'TEMP_BTREE',
        shortLabel: 'Temp B-Tree',
        description: 'Materialized temporary B-Tree sort or grouping in query execution.',
        badgeClass: 'bg-amber-50 text-amber-900 ring-amber-200',
        dotClass: 'bg-amber-600',
    },
    FULL_SCAN: {
        label: 'FULL_SCAN',
        shortLabel: 'Full Scan',
        description: 'Full table scan detected across primary or relational tables.',
        badgeClass: 'bg-rose-50 text-rose-800 ring-rose-200',
        dotClass: 'bg-rose-600',
    },
}

export function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

export function isEmptyFilterValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true
    }
    if (Array.isArray(value)) {
        return value.every(isEmptyFilterValue)
    }
    if (isRecord(value)) {
        if ('combinator' in value && 'rules' in value && Array.isArray(value.rules)) {
            return value.rules.length === 0
        }
        return Object.values(value).every(isEmptyFilterValue)
    }
    return false
}

/**
 * Drop empty/inactive filter entries (null, undefined, '', [], empty objects)
 * while preserving active falsy filter values (false, 0) to satisfy maxFilterCount(8).
 */
export function cleanActiveFilters(
    filters: Record<string, unknown> | null | undefined,
): Record<string, unknown> | null {
    if (!isRecord(filters)) {
        return null
    }
    const active: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(filters)) {
        if (!isEmptyFilterValue(value)) {
            active[key] = value
        }
    }
    return Object.keys(active).length > 0 ? active : null
}

export function isFiniteNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value)
}

export function isStressPlanBadge(value: unknown): value is StressPlanBadge {
    return typeof value === 'string' && PLAN_BADGES.has(value)
}

export function isStressPlanScope(value: unknown): value is StressPlanScope {
    return typeof value === 'string' && PLAN_SCOPES.has(value)
}

export function isStressBurstPreset(value: unknown): value is StressBurstPreset {
    return typeof value === 'string' && BURST_PRESETS.has(value)
}

export function isExplainBinding(value: unknown): value is StressExplainBinding {
    return (
        value === null ||
        typeof value === 'string' ||
        typeof value === 'boolean' ||
        isFiniteNumber(value)
    )
}

export function formatNumber(value: number): string {
    return NUMBER_FORMATTER.format(value)
}

export function formatBytes(bytes: number | null): string {
    if (bytes === null) {
        return 'in-memory'
    }
    if (bytes < 1024) {
        return `${bytes} B`
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`
    }
    if (bytes < 1024 * 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
    }
    return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`
}

export function formatDurationMs(ms: number): string {
    return `${ms.toFixed(ms >= 100 ? 1 : 2)} ms`
}

export function extractXsrfToken(): string | null {
    if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
        return null
    }
    for (const cookie of document.cookie.split(';')) {
        const idx = cookie.indexOf('=')
        if (idx === -1) {
            continue
        }
        if (cookie.slice(0, idx).trim() !== 'XSRF-TOKEN') {
            continue
        }
        const value = cookie.slice(idx + 1).trim()
        if (value === '') {
            return null
        }
        try {
            return decodeURIComponent(value)
        } catch {
            return value
        }
    }
    return null
}

export function buildStressGetHeaders(): Record<string, string> {
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
}

export function buildStressPostHeaders(): Record<string, string> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
    const xsrfToken = extractXsrfToken()
    if (xsrfToken !== null) {
        headers['X-XSRF-TOKEN'] = xsrfToken
    }
    return headers
}

export function appendStressQueryParams(url: string, config: DemoStressConfigState): string {
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('pagination_mode', config.pagination_mode)
    params.set('count_strategy', config.count_strategy)

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

function readErrorMessage(body: unknown, status: number): string {
    if (isRecord(body) && typeof body.message === 'string' && body.message.trim() !== '') {
        return body.message
    }
    return `Request failed with HTTP ${status}.`
}

export async function postStressJson<T>(
    url: string,
    payload: unknown,
    guard: (value: unknown) => value is T,
    invalidMessage: string,
    signal?: AbortSignal,
): Promise<T> {
    if (typeof fetch !== 'function') {
        throw new Error('Fetch API is unavailable in this environment.')
    }

    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: buildStressPostHeaders(),
        body: JSON.stringify(payload),
        signal,
    })

    let body: unknown = null
    try {
        body = await response.json()
    } catch {
        body = null
    }

    if (!response.ok) {
        throw new Error(readErrorMessage(body, response.status))
    }

    if (!guard(body)) {
        throw new Error(invalidMessage)
    }

    return body
}

export async function fetchStressJson(
    url: string,
    signal?: AbortSignal,
): Promise<Record<string, unknown>> {
    if (typeof fetch !== 'function') {
        throw new Error('Fetch API is unavailable in this environment.')
    }

    const response = await fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: buildStressGetHeaders(),
        signal,
    })

    let body: unknown = null
    try {
        body = await response.json()
    } catch {
        body = null
    }

    if (!response.ok) {
        throw new Error(readErrorMessage(body, response.status))
    }

    if (!isRecord(body)) {
        throw new Error('Invalid JSON object payload returned by table endpoint.')
    }

    return body
}

export function isValidBenchmarkItem(value: unknown): value is DemoStressBenchmarkItem {
    if (!isRecord(value)) {
        return false
    }

    return (
        typeof value.key === 'string' &&
        typeof value.label === 'string' &&
        typeof value.description === 'string' &&
        isFiniteNumber(value.duration_ms) &&
        isFiniteNumber(value.query_count) &&
        isFiniteNumber(value.rows_returned)
    )
}

export function isValidBenchmarkReport(value: unknown): value is DemoStressBenchmarkReport {
    if (!isRecord(value)) {
        return false
    }

    return (
        typeof value.ran_at === 'string' &&
        isFiniteNumber(value.total_duration_ms) &&
        isFiniteNumber(value.total_queries) &&
        Array.isArray(value.benchmarks) &&
        value.benchmarks.every(isValidBenchmarkItem)
    )
}

export function isValidExplainWaterfall(value: unknown): value is StressTelemetryWaterfall {
    if (!isRecord(value)) {
        return false
    }

    return (
        isFiniteNumber(value.validate_ms) &&
        isFiniteNumber(value.query_ms) &&
        isFiniteNumber(value.count_ms) &&
        isFiniteNumber(value.hydrate_ms) &&
        isFiniteNumber(value.serialize_ms) &&
        isFiniteNumber(value.total_ms)
    )
}

export function isValidExplainQueryEntry(value: unknown): value is StressExplainQueryEntry {
    if (!isRecord(value)) {
        return false
    }

    return (
        typeof value.sql === 'string' &&
        Array.isArray(value.bindings) &&
        value.bindings.every(isExplainBinding) &&
        isFiniteNumber(value.time_ms) &&
        isStressPlanBadge(value.plan_badge) &&
        Array.isArray(value.plan_lines) &&
        value.plan_lines.every((line) => typeof line === 'string') &&
        isStressPlanScope(value.plan_scope) &&
        typeof value.uses_index === 'boolean'
    )
}

export function isValidExplainTelemetry(value: unknown): value is StressTelemetrySnapshot {
    if (!isRecord(value)) {
        return false
    }

    return (
        isFiniteNumber(value.wall_ms) &&
        isFiniteNumber(value.sql_total_ms) &&
        isFiniteNumber(value.query_count) &&
        isFiniteNumber(value.memory_peak_mb) &&
        isStressPlanBadge(value.worst_plan) &&
        isStressPlanBadge(value.primary_plan) &&
        isValidExplainWaterfall(value.waterfall) &&
        Array.isArray(value.queries) &&
        value.queries.every(isValidExplainQueryEntry)
    )
}

export function isValidExplainResponse(value: unknown): value is DemoStressExplainResponse {
    if (!isRecord(value)) {
        return false
    }

    return (
        value.ok === true &&
        (value.table === 'shipments' ||
            value.table === 'wide' ||
            value.table === 'virtualized') &&
        isValidExplainTelemetry(value.telemetry) &&
        isRecord(value.meta) &&
        isFiniteNumber(value.row_count)
    )
}

export function isValidStreamMutationsResponse(
    value: unknown,
): value is DemoStressStreamMutationsResponse {
    if (!isRecord(value)) {
        return false
    }

    return (
        value.ok === true &&
        (value.action === 'insert' || value.action === 'cleanup') &&
        isFiniteNumber(value.inserted_count) &&
        isFiniteNumber(value.deleted_count) &&
        Array.isArray(value.inserted_references) &&
        value.inserted_references.every((ref) => typeof ref === 'string') &&
        isFiniteNumber(value.active_drift_count)
    )
}

function isValidBurstPercentiles(value: unknown): value is StressBurstPercentiles {
    if (!isRecord(value)) {
        return false
    }

    return (
        isFiniteNumber(value.p50) &&
        isFiniteNumber(value.p90) &&
        isFiniteNumber(value.p95) &&
        isFiniteNumber(value.p99) &&
        isFiniteNumber(value.min) &&
        isFiniteNumber(value.max)
    )
}

function isValidBurstRunEntry(value: unknown): value is StressBurstRunEntry {
    if (!isRecord(value)) {
        return false
    }

    return (
        isFiniteNumber(value.iteration) &&
        isFiniteNumber(value.wall_ms) &&
        isFiniteNumber(value.sql_total_ms) &&
        isFiniteNumber(value.query_count) &&
        isStressPlanBadge(value.worst_plan)
    )
}

export function isValidChaosBurstResponse(value: unknown): value is DemoStressChaosBurstResponse {
    if (!isRecord(value)) {
        return false
    }

    return (
        value.ok === true &&
        isStressBurstPreset(value.preset) &&
        isFiniteNumber(value.iterations) &&
        isValidBurstPercentiles(value.percentiles) &&
        Array.isArray(value.samples) &&
        value.samples.every(isFiniteNumber) &&
        Array.isArray(value.runs) &&
        value.runs.every(isValidBurstRunEntry) &&
        isFiniteNumber(value.sla_budget_ms) &&
        typeof value.sla_passed === 'boolean' &&
        isStressPlanBadge(value.worst_plan) &&
        (value.memory_peak_mb === undefined || isFiniteNumber(value.memory_peak_mb))
    )
}

export function readDebugTelemetry(payload: unknown): TableDebugTelemetry | null {
    if (!isRecord(payload) || !isRecord(payload.debug)) {
        return null
    }

    const candidate = payload.debug
    const duration_ms = isFiniteNumber(candidate.duration_ms) ? candidate.duration_ms : undefined
    const query_count = isFiniteNumber(candidate.query_count) ? candidate.query_count : undefined

    if (duration_ms === undefined && query_count === undefined) {
        return null
    }

    return {
        duration_ms,
        query_count,
    }
}

export function isIndexedPlan(plan: StressPlanBadge): boolean {
    return plan === 'COVERING_INDEX' || plan === 'INDEX_SEEK'
}

export interface BuildScorecardInput {
    latestBenchmark: DemoStressBenchmarkReport | null
    latestBurst: DemoStressChaosBurstResponse | null
    latestExplain: StressTelemetrySnapshot | null
    driftResult: StressDriftCheckResult | null
    raceResult: StressRaceTestResult | null
    browserMetrics: StressBrowserMetrics
}

export function buildStressSlaScorecard(input: BuildScorecardInput): StressSlaScorecard {
    const worstPlan = input.latestExplain?.worst_plan ?? input.latestBurst?.worst_plan ?? null

    const checks: StressSlaScorecardCheck[] = [
        {
            key: 'benchmark_suite',
            label: '5-Workload Server Benchmark',
            status:
                input.latestBenchmark === null
                    ? 'pending'
                    : input.latestBenchmark.total_duration_ms <= 250
                      ? 'pass'
                      : 'fail',
            measured:
                input.latestBenchmark === null
                    ? 'Not run'
                    : `${formatDurationMs(input.latestBenchmark.total_duration_ms)} (${input.latestBenchmark.total_queries} SQL)`,
            target: '<= 250.0 ms total',
        },
        {
            key: 'burst_sla',
            label: 'Concurrent Burst p95 SLA',
            status:
                input.latestBurst === null
                    ? 'pending'
                    : input.latestBurst.sla_passed
                      ? 'pass'
                      : 'fail',
            measured:
                input.latestBurst === null
                    ? 'Not run'
                    : `p95 ${formatDurationMs(input.latestBurst.percentiles.p95)}`,
            target:
                input.latestBurst === null
                    ? 'Within preset SLA budget'
                    : `<= ${formatDurationMs(input.latestBurst.sla_budget_ms)}`,
        },
        {
            key: 'explain_plan',
            label: 'Worst SQLite EXPLAIN Plan',
            status:
                worstPlan === null ? 'pending' : isIndexedPlan(worstPlan) ? 'pass' : 'fail',
            measured: worstPlan ?? 'Not profiled',
            target: 'COVERING_INDEX or INDEX_SEEK',
        },
        {
            key: 'drift_stability',
            label: 'Cursor Pagination Drift Stability',
            status:
                input.driftResult === null
                    ? 'pending'
                    : input.driftResult.cursor_duplicate_ids.length === 0
                      ? 'pass'
                      : 'fail',
            measured:
                input.driftResult === null
                    ? 'Not run'
                    : `Cursor ${input.driftResult.cursor_duplicate_ids.length} dupes · Offset ${input.driftResult.offset_duplicate_ids.length} dupes`,
            target: '0 cursor duplicates',
        },
        {
            key: 'stale_race',
            label: 'Stale-Request Abort Guard',
            status:
                input.raceResult === null
                    ? 'pending'
                    : input.raceResult.in_order && input.raceResult.applied_count === 1
                      ? 'pass'
                      : 'fail',
            measured:
                input.raceResult === null
                    ? 'Not run'
                    : `${input.raceResult.aborted_count} aborted / ${input.raceResult.applied_count} applied`,
            target: '4 aborted / 1 applied in order',
        },
        {
            key: 'browser_cls',
            label: 'Browser Layout Shift (CLS)',
            status: input.browserMetrics.cls <= 0.05 ? 'pass' : 'fail',
            measured: input.browserMetrics.cls.toFixed(3),
            target: '<= 0.050',
        },
        {
            key: 'browser_dom',
            label: 'Active DOM Node Budget',
            status: input.browserMetrics.dom_nodes <= 3000 ? 'pass' : 'fail',
            measured: `${formatNumber(input.browserMetrics.dom_nodes)} nodes`,
            target: '<= 3,000 nodes',
        },
        {
            key: 'browser_fps',
            label: 'Client Frame Rate (RAF FPS)',
            status:
                input.browserMetrics.fps === null
                    ? 'pending'
                    : input.browserMetrics.fps >= 30
                      ? 'pass'
                      : 'fail',
            measured:
                input.browserMetrics.fps === null ? 'Sampling…' : `${input.browserMetrics.fps} fps`,
            target: '>= 30 fps',
        },
    ]

    let passedCount = 0
    let failedCount = 0
    let pendingCount = 0

    for (const check of checks) {
        if (check.status === 'pass') {
            passedCount += 1
        } else if (check.status === 'fail') {
            failedCount += 1
        } else {
            pendingCount += 1
        }
    }

    const overallStatus =
        failedCount > 0 ? 'fail' : pendingCount === 0 ? 'pass' : 'partial'

    return {
        generated_at: new Date().toISOString(),
        overall_status: overallStatus,
        passed_count: passedCount,
        failed_count: failedCount,
        pending_count: pendingCount,
        checks,
        browser_metrics: input.browserMetrics,
        latest_benchmark_ms: input.latestBenchmark?.total_duration_ms ?? null,
        latest_burst_p95_ms: input.latestBurst?.percentiles.p95 ?? null,
        worst_plan: worstPlan,
    }
}

export function formatStressScorecardMarkdown(scorecard: StressSlaScorecard): string {
    const lines: string[] = [
        `# Tabula Stress-Testing Lab SLA Scorecard`,
        ``,
        `- **Generated:** ${scorecard.generated_at}`,
        `- **Overall Status:** ${scorecard.overall_status.toUpperCase()} (${scorecard.passed_count} passed, ${scorecard.failed_count} failed, ${scorecard.pending_count} pending)`,
        ``,
        `| Check | Status | Measured | Target |`,
        `| --- | --- | --- | --- |`,
    ]

    for (const check of scorecard.checks) {
        lines.push(
            `| ${check.label} | ${check.status.toUpperCase()} | ${check.measured} | ${check.target} |`,
        )
    }

    return lines.join('\n')
}

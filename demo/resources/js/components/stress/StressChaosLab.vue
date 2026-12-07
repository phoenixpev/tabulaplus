<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import type {
    DemoStressBenchmarkReport,
    DemoStressChaosBurstResponse,
    DemoStressExplainResponse,
    DemoStressStreamMutationsResponse,
    StressBrowserMetrics,
    StressBurstPreset,
    StressDriftCheckResult,
    StressDriftCheckRow,
    StressRaceRequestEntry,
    StressRaceTestResult,
    StressTelemetrySnapshot,
} from '@/types/demo'
import {
    PLAN_BADGE_META,
    buildStressGetHeaders,
    buildStressSlaScorecard,
    fetchStressJson,
    formatDurationMs,
    formatStressScorecardMarkdown,
    isFiniteNumber,
    isRecord,
    isStressBurstPreset,
    isValidChaosBurstResponse,
    isValidExplainResponse,
    isValidStreamMutationsResponse,
    postStressJson,
} from './stressGuards'

interface LiveRaceState {
    depth: 1 | 40000
    untuned: DemoStressExplainResponse['telemetry']
    tuned: DemoStressExplainResponse['telemetry']
}

const BURST_PRESET_OPTIONS: ReadonlyArray<{ value: StressBurstPreset; label: string }> = [
    { value: 'cursor', label: 'Cursor + Capped (Baseline)' },
    { value: 'fanout', label: '5-Relation Fan-Out' },
    { value: 'search', label: 'Prefix Reference Search' },
    { value: 'offset_exact', label: 'Offset + Exact (Untuned)' },
    { value: 'wide', label: 'Wide 50-Column Matrix' },
]

const STALE_RACE_TERMS = [
    'SHP-0001',
    'SHP-0002',
    'SHP-0003',
    'SHP-0004',
    'SHP-0005',
] as const

const props = defineProps<{
    seeded: boolean
    latestBenchmark: DemoStressBenchmarkReport | null
    latestExplain: StressTelemetrySnapshot | null
    browserMetrics: StressBrowserMetrics
}>()

const emit = defineEmits<{
    mutationsChanged: []
}>()

// Side-by-side Live Race state
const raceDepth = shallowRef<1 | 40000>(40000)
const isRunningRace = shallowRef(false)
const raceError = shallowRef<string | null>(null)
const liveRace = shallowRef<LiveRaceState | null>(null)

// Drift Visualizer state
const isMutatingDrift = shallowRef(false)
const isCheckingDrift = shallowRef(false)
const driftError = shallowRef<string | null>(null)
const activeDriftCount = shallowRef<number>(0)
const lastInsertedRefs = shallowRef<string[]>([])
const driftResult = shallowRef<StressDriftCheckResult | null>(null)

// Concurrent Burst state
const burstPreset = shallowRef<StressBurstPreset>('cursor')
const burstIterations = shallowRef<number>(5)
const isRunningBurst = shallowRef(false)
const burstError = shallowRef<string | null>(null)
const burstResult = shallowRef<DemoStressChaosBurstResponse | null>(null)

// Stale-request race test & SLA scorecard state
const isRunningStaleRace = shallowRef(false)
const staleRaceError = shallowRef<string | null>(null)
const staleRaceResult = shallowRef<StressRaceTestResult | null>(null)
const copiedScorecard = shallowRef(false)
const scorecardNotice = shallowRef<string | null>(null)

const activeControllers = new Set<AbortController>()
let copyResetTimer: ReturnType<typeof setTimeout> | undefined
let disposed = false

onScopeDispose(() => {
    disposed = true
    for (const controller of activeControllers) {
        controller.abort()
    }
    activeControllers.clear()
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
})

function registerController(): AbortController {
    const controller = new AbortController()
    activeControllers.add(controller)
    return controller
}

function releaseController(controller: AbortController): void {
    activeControllers.delete(controller)
}

function isAbortError(error: unknown): boolean {
    if (error instanceof DOMException && error.name === 'AbortError') {
        return true
    }
    return error instanceof Error && error.name === 'AbortError'
}

function extractDriftRows(payload: Record<string, unknown>): StressDriftCheckRow[] {
    if (!Array.isArray(payload.data)) {
        return []
    }
    const rows: StressDriftCheckRow[] = []
    for (const item of payload.data) {
        if (!isRecord(item) || !isRecord(item.cells)) {
            continue
        }
        const id = item.cells.id
        const referenceCode = item.cells.reference_code
        if (isFiniteNumber(id) && typeof referenceCode === 'string') {
            rows.push({ id, reference_code: referenceCode })
        }
    }
    return rows
}

function extractNextCursor(payload: Record<string, unknown>): string | null {
    if (!isRecord(payload.meta)) {
        return null
    }
    return typeof payload.meta.next_cursor === 'string' && payload.meta.next_cursor !== ''
        ? payload.meta.next_cursor
        : null
}

function findDuplicateIds(
    page1: readonly StressDriftCheckRow[],
    page2: readonly StressDriftCheckRow[],
): number[] {
    const page1Ids = new Set(page1.map((row) => row.id))
    const duplicates: number[] = []
    for (const row of page2) {
        if (page1Ids.has(row.id) && !duplicates.includes(row.id)) {
            duplicates.push(row.id)
        }
    }
    return duplicates
}

async function runLiveRace(): Promise<void> {
    if (!props.seeded || isRunningRace.value) {
        return
    }
    isRunningRace.value = true
    raceError.value = null
    const controller = registerController()
    const depth = raceDepth.value

    try {
        const [untunedRes, tunedRes] = await Promise.all([
            postStressJson(
                '/demo/stress-test/explain',
                {
                    table: 'shipments',
                    pagination_mode: 'offset',
                    count_strategy: 'exact',
                    page: depth,
                    per_page: 25,
                    sort: 'id',
                    direction: 'desc',
                },
                isValidExplainResponse,
                'Invalid untuned explain response payload.',
                controller.signal,
            ),
            postStressJson(
                '/demo/stress-test/explain',
                {
                    table: 'shipments',
                    pagination_mode: 'cursor',
                    count_strategy: 'capped',
                    per_page: 25,
                    sort: 'id',
                    direction: 'desc',
                },
                isValidExplainResponse,
                'Invalid tuned explain response payload.',
                controller.signal,
            ),
        ])

        if (!disposed) {
            liveRace.value = {
                depth,
                untuned: untunedRes.telemetry,
                tuned: tunedRes.telemetry,
            }
        }
    } catch (error) {
        if (!disposed && !isAbortError(error)) {
            raceError.value =
                error instanceof Error ? error.message : 'Unable to execute live race comparison.'
        }
    } finally {
        releaseController(controller)
        if (!disposed) {
            isRunningRace.value = false
        }
    }
}

async function runStreamMutation(action: 'insert' | 'cleanup'): Promise<DemoStressStreamMutationsResponse | null> {
    if (!props.seeded || isMutatingDrift.value) {
        return null
    }
    isMutatingDrift.value = true
    driftError.value = null
    const controller = registerController()

    try {
        const response = await postStressJson(
            '/demo/stress-test/stream-mutations',
            action === 'insert' ? { action: 'insert', count: 3 } : { action: 'cleanup' },
            isValidStreamMutationsResponse,
            'Invalid stream mutation response payload.',
            controller.signal,
        )
        if (disposed) {
            return null
        }
        activeDriftCount.value = response.active_drift_count
        if (response.inserted_references.length > 0) {
            lastInsertedRefs.value = response.inserted_references
        } else if (action === 'cleanup') {
            lastInsertedRefs.value = []
        }
        emit('mutationsChanged')
        return response
    } catch (error) {
        if (!disposed && !isAbortError(error)) {
            driftError.value =
                error instanceof Error ? error.message : 'Unable to mutate synthetic drift rows.'
        }
        return null
    } finally {
        releaseController(controller)
        if (!disposed) {
            isMutatingDrift.value = false
        }
    }
}

async function runDriftCheck(): Promise<void> {
    if (!props.seeded || isCheckingDrift.value || isMutatingDrift.value) {
        return
    }
    isCheckingDrift.value = true
    driftError.value = null
    const controller = registerController()

    try {
        const [offsetP1Payload, cursorP1Payload] = await Promise.all([
            fetchStressJson(
                '/demo/stress-test/shipments?pagination_mode=offset&count_strategy=capped&stress[per_page]=15&stress[page]=1',
                controller.signal,
            ),
            fetchStressJson(
                '/demo/stress-test/shipments?pagination_mode=cursor&count_strategy=capped&stress[per_page]=15',
                controller.signal,
            ),
        ])

        const offsetPage1 = extractDriftRows(offsetP1Payload)
        const cursorPage1 = extractDriftRows(cursorP1Payload)
        const nextCursor = extractNextCursor(cursorP1Payload)

        const mutationRes = await postStressJson(
            '/demo/stress-test/stream-mutations',
            { action: 'insert', count: 3 },
            isValidStreamMutationsResponse,
            'Invalid stream mutation response payload.',
            controller.signal,
        )
        if (disposed) {
            return
        }
        activeDriftCount.value = mutationRes.active_drift_count
        lastInsertedRefs.value = mutationRes.inserted_references

        const cursorPage2Url =
            nextCursor !== null
                ? `/demo/stress-test/shipments?pagination_mode=cursor&count_strategy=capped&stress[per_page]=15&stress[cursor]=${encodeURIComponent(nextCursor)}`
                : '/demo/stress-test/shipments?pagination_mode=cursor&count_strategy=capped&stress[per_page]=15'

        const [offsetP2Payload, cursorP2Payload] = await Promise.all([
            fetchStressJson(
                '/demo/stress-test/shipments?pagination_mode=offset&count_strategy=capped&stress[per_page]=15&stress[page]=2',
                controller.signal,
            ),
            fetchStressJson(cursorPage2Url, controller.signal),
        ])

        if (disposed) {
            return
        }
        const offsetPage2 = extractDriftRows(offsetP2Payload)
        const cursorPage2 = extractDriftRows(cursorP2Payload)

        driftResult.value = {
            ran_at: new Date().toISOString(),
            inserted_references: mutationRes.inserted_references,
            active_drift_count: mutationRes.active_drift_count,
            offset_page1: offsetPage1,
            offset_page2: offsetPage2,
            offset_duplicate_ids: findDuplicateIds(offsetPage1, offsetPage2),
            cursor_page1: cursorPage1,
            cursor_page2: cursorPage2,
            cursor_duplicate_ids: findDuplicateIds(cursorPage1, cursorPage2),
        }
        emit('mutationsChanged')
    } catch (error) {
        if (!disposed && !isAbortError(error)) {
            driftError.value =
                error instanceof Error ? error.message : 'Unable to execute page drift check.'
        }
    } finally {
        releaseController(controller)
        if (!disposed) {
            isCheckingDrift.value = false
        }
    }
}

async function runChaosBurst(): Promise<void> {
    if (!props.seeded || isRunningBurst.value) {
        return
    }
    isRunningBurst.value = true
    burstError.value = null
    const controller = registerController()

    try {
        const res = await postStressJson(
            '/demo/stress-test/chaos/burst',
            {
                preset: burstPreset.value,
                iterations: burstIterations.value,
            },
            isValidChaosBurstResponse,
            'Invalid chaos burst response payload.',
            controller.signal,
        )
        if (!disposed) {
            burstResult.value = res
        }
    } catch (error) {
        if (!disposed && !isAbortError(error)) {
            burstError.value =
                error instanceof Error ? error.message : 'Unable to execute chaos burst.'
        }
    } finally {
        releaseController(controller)
        if (!disposed) {
            isRunningBurst.value = false
        }
    }
}

async function runStaleRequestRaceTest(): Promise<void> {
    if (!props.seeded || isRunningStaleRace.value || typeof fetch !== 'function') {
        return
    }
    isRunningStaleRace.value = true
    staleRaceError.value = null

    const total = STALE_RACE_TERMS.length
    const entries: StressRaceRequestEntry[] = STALE_RACE_TERMS.map((term, idx) => ({
        sequence: idx + 1,
        search_term: term,
        status: 'pending',
        duration_ms: null,
        rows_returned: null,
        message: 'Queued',
    }))

    let latestSeq = 0
    const inFlight: Array<{ seq: number; controller: AbortController }> = []

    const promises = STALE_RACE_TERMS.map(async (term, idx) => {
        const seq = idx + 1
        latestSeq = seq
        const controller = registerController()

        for (const prev of inFlight) {
            if (!prev.controller.signal.aborted) {
                prev.controller.abort()
                const target = entries[prev.seq - 1]
                if (target) {
                    target.status = 'aborted'
                    target.message = `Aborted by request #${seq}`
                }
            }
        }
        inFlight.push({ seq, controller })

        const startedAt = Date.now()
        const url = `/demo/stress-test/shipments?pagination_mode=cursor&count_strategy=capped&stress[per_page]=15&stress[search]=${encodeURIComponent(term)}`

        try {
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: buildStressGetHeaders(),
                signal: controller.signal,
            })

            const entry = entries[idx]
            if (!entry) {
                return
            }
            entry.duration_ms = Math.max(0, Date.now() - startedAt)

            if (controller.signal.aborted) {
                entry.status = 'aborted'
                entry.message = 'Aborted via AbortController before apply'
                return
            }

            if (seq !== latestSeq) {
                entry.status = 'stale_ignored'
                entry.message = `Superseded by sequence #${latestSeq}`
                return
            }

            let body: unknown = null
            try {
                body = await response.json()
            } catch {
                body = null
            }

            if (controller.signal.aborted) {
                entry.status = 'aborted'
                entry.message = 'Aborted via AbortController before apply'
                return
            }

            if (seq !== latestSeq) {
                entry.status = 'stale_ignored'
                entry.message = `Superseded by sequence #${latestSeq}`
                return
            }

            if (!response.ok) {
                entry.status = 'error'
                entry.message = `HTTP ${response.status}`
                return
            }

            const rowsCount =
                isRecord(body) && Array.isArray(body.data) ? body.data.length : 0
            entry.status = 'applied'
            entry.rows_returned = rowsCount
            entry.message = `Applied #${seq} (${rowsCount} rows)`
        } catch (error) {
            const entry = entries[idx]
            if (!entry) {
                return
            }
            entry.duration_ms = Math.max(0, Date.now() - startedAt)
            if (controller.signal.aborted || isAbortError(error)) {
                entry.status = 'aborted'
                entry.message = 'Aborted via AbortController'
            } else {
                entry.status = 'error'
                entry.message = error instanceof Error ? error.message : 'Request failed'
            }
        } finally {
            releaseController(controller)
        }
    })

    try {
        await Promise.allSettled(promises)
        if (disposed) {
            return
        }
        const abortedCount = entries.filter((item) => item.status === 'aborted').length
        const appliedEntries = entries.filter((item) => item.status === 'applied')
        const [firstApplied] = appliedEntries
        const appliedSequence =
            appliedEntries.length === 1 && firstApplied !== undefined ? firstApplied.sequence : null

        staleRaceResult.value = {
            ran_at: new Date().toISOString(),
            total_requests: total,
            aborted_count: abortedCount,
            applied_count: appliedEntries.length,
            applied_sequence: appliedSequence,
            in_order: appliedEntries.length === 1 && appliedSequence === total,
            entries,
        }
    } catch (error) {
        if (!disposed) {
            staleRaceError.value =
                error instanceof Error ? error.message : 'Stale-request race test failed.'
        }
    } finally {
        if (!disposed) {
            isRunningStaleRace.value = false
        }
    }
}

function onBurstPresetChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement && isStressBurstPreset(target.value)) {
        burstPreset.value = target.value
    }
}

function onBurstIterationsInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const parsed = Number.parseInt(target.value, 10)
    if (Number.isFinite(parsed)) {
        burstIterations.value = Math.max(3, Math.min(12, parsed))
    }
}

const raceMetrics = computed(() => {
    if (liveRace.value === null) {
        return null
    }
    const untunedMs = liveRace.value.untuned.wall_ms
    const tunedMs = liveRace.value.tuned.wall_ms
    const maxMs = Math.max(untunedMs, tunedMs, 0.01)
    const speedup = untunedMs / Math.max(0.01, tunedMs)

    return {
        untunedWidthPct: Math.max(4, (untunedMs / maxMs) * 100),
        tunedWidthPct: Math.max(4, (tunedMs / maxMs) * 100),
        speedupLabel:
            speedup >= 1
                ? `${speedup.toFixed(1)}× faster`
                : `${(tunedMs / Math.max(0.01, untunedMs)).toFixed(1)}× delta`,
    }
})

const percentileBars = computed(() => {
    const result = burstResult.value
    if (result === null) {
        return []
    }
    const p = result.percentiles
    const scaleMax = Math.max(p.p99, result.sla_budget_ms, 0.01)
    const items = [
        { key: 'p50', label: 'p50', ms: p.p50 },
        { key: 'p90', label: 'p90', ms: p.p90 },
        { key: 'p95', label: 'p95', ms: p.p95 },
        { key: 'p99', label: 'p99', ms: p.p99 },
    ]
    return items.map((item) => ({
        ...item,
        widthPct: Math.max(4, Math.min(100, (item.ms / scaleMax) * 100)),
        exceedsBudget: item.ms > result.sla_budget_ms,
    }))
})

const scorecard = computed(() =>
    buildStressSlaScorecard({
        latestBenchmark: props.latestBenchmark,
        latestBurst: burstResult.value,
        latestExplain: props.latestExplain,
        driftResult: driftResult.value,
        raceResult: staleRaceResult.value,
        browserMetrics: props.browserMetrics,
    }),
)

async function copyScorecardMarkdown(): Promise<void> {
    scorecardNotice.value = null
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        scorecardNotice.value = 'Clipboard API unavailable in this environment.'
        return
    }
    try {
        await navigator.clipboard.writeText(formatStressScorecardMarkdown(scorecard.value))
        copiedScorecard.value = true
        if (copyResetTimer !== undefined) {
            clearTimeout(copyResetTimer)
        }
        copyResetTimer = setTimeout(() => {
            copiedScorecard.value = false
            copyResetTimer = undefined
        }, 1800)
    } catch {
        scorecardNotice.value = 'Clipboard write permission was denied.'
    }
}

function downloadScorecardJson(): void {
    scorecardNotice.value = null
    if (
        typeof Blob === 'undefined' ||
        typeof URL === 'undefined' ||
        typeof URL.createObjectURL !== 'function' ||
        typeof document === 'undefined'
    ) {
        scorecardNotice.value = 'Blob download API is unavailable in this environment.'
        return
    }

    const blob = new Blob([JSON.stringify(scorecard.value, null, 2)], {
        type: 'application/json',
    })
    const objectUrl = URL.createObjectURL(blob)
    try {
        const link = document.createElement('a')
        link.href = objectUrl
        link.download = 'tabula-stress-sla-scorecard.json'
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
    } finally {
        if (typeof URL.revokeObjectURL === 'function') {
            URL.revokeObjectURL(objectUrl)
        }
    }
}
</script>

<template>
    <div data-testid="stress-chaos-lab" class="space-y-6">
        <!-- 1. Side-by-Side Slow vs. Tuned Live Race -->
        <section
            data-testid="stress-race-lab"
            aria-label="Slow versus tuned pagination live race"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="space-y-0.5">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Side-by-Side "Slow vs. Tuned" Live Race
                    </h2>
                    <p class="text-xs text-slate-600">
                        Profiles <code class="font-mono text-slate-800">Offset + Exact</code> against <code class="font-mono text-slate-800">Cursor + Capped</code> in parallel via <code class="font-mono text-slate-800">POST /demo/stress-test/explain</code>.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div
                        role="group"
                        aria-label="Race depth"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            type="button"
                            data-race-depth="1"
                            :aria-pressed="raceDepth === 1"
                            class="inline-flex min-h-8 items-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors"
                            :class="
                                raceDepth === 1
                                    ? 'bg-indigo-600 text-white shadow-2xs'
                                    : 'text-slate-700 hover:bg-white hover:text-slate-950'
                            "
                            @click="raceDepth = 1"
                        >
                            Page 1
                        </button>
                        <button
                            type="button"
                            data-race-depth="40000"
                            :aria-pressed="raceDepth === 40000"
                            class="inline-flex min-h-8 items-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors"
                            :class="
                                raceDepth === 40000
                                    ? 'bg-indigo-600 text-white shadow-2xs'
                                    : 'text-slate-700 hover:bg-white hover:text-slate-950'
                            "
                            @click="raceDepth = 40000"
                        >
                            Page 40,000
                        </button>
                    </div>

                    <button
                        type="button"
                        data-testid="run-live-race"
                        :disabled="!props.seeded || isRunningRace"
                        class="inline-flex min-h-9 items-center justify-center gap-2 rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                        @click="runLiveRace"
                    >
                        {{ isRunningRace ? 'Racing…' : 'Run Live Race' }}
                    </button>
                </div>
            </div>

            <div
                v-if="raceError !== null"
                data-testid="stress-race-error"
                role="alert"
                class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-900"
            >
                {{ raceError }}
            </div>

            <div v-if="liveRace !== null && raceMetrics !== null" data-testid="stress-race-results" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3.5 py-2 text-xs">
                    <span class="font-medium text-emerald-950">
                        Cursor + Capped vs. Offset + Exact (page {{ liveRace.depth.toLocaleString('en-US') }})
                    </span>
                    <span
                        data-testid="stress-race-speedup"
                        class="rounded-full bg-emerald-100 px-2.5 py-0.5 font-mono text-xs font-semibold text-emerald-900 tabular-nums"
                    >
                        {{ raceMetrics.speedupLabel }}
                    </span>
                </div>

                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                    <article
                        data-race-lane="untuned"
                        class="space-y-2.5 rounded-lg border border-amber-200 bg-amber-50/40 p-3.5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold text-slate-900">
                                Untuned · Offset + Exact (Page {{ liveRace.depth.toLocaleString('en-US') }})
                            </h3>
                            <span
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                :class="PLAN_BADGE_META[liveRace.untuned.worst_plan].badgeClass"
                            >
                                {{ liveRace.untuned.worst_plan }}
                            </span>
                        </div>
                        <div class="h-3 w-full overflow-hidden rounded-full bg-amber-100">
                            <div
                                class="h-full rounded-full bg-amber-500 transition-all duration-300"
                                :style="{ width: `${raceMetrics.untunedWidthPct}%` }"
                            />
                        </div>
                        <dl class="flex flex-wrap items-center gap-4 font-mono text-xs text-slate-700 tabular-nums">
                            <div>
                                <dt class="sr-only">Wall time</dt>
                                <dd>Wall: <strong class="text-slate-950">{{ formatDurationMs(liveRace.untuned.wall_ms) }}</strong></dd>
                            </div>
                            <div>
                                <dt class="sr-only">SQL time</dt>
                                <dd>SQL: <strong class="text-slate-950">{{ formatDurationMs(liveRace.untuned.sql_total_ms) }}</strong></dd>
                            </div>
                            <div>
                                <dt class="sr-only">Queries</dt>
                                <dd>{{ liveRace.untuned.query_count }} queries</dd>
                            </div>
                        </dl>
                    </article>

                    <article
                        data-race-lane="tuned"
                        class="space-y-2.5 rounded-lg border border-emerald-200 bg-emerald-50/40 p-3.5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-xs font-semibold text-slate-900">
                                Tuned · Cursor + Capped
                            </h3>
                            <span
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                :class="PLAN_BADGE_META[liveRace.tuned.worst_plan].badgeClass"
                            >
                                {{ liveRace.tuned.worst_plan }}
                            </span>
                        </div>
                        <div class="h-3 w-full overflow-hidden rounded-full bg-emerald-100">
                            <div
                                class="h-full rounded-full bg-emerald-600 transition-all duration-300"
                                :style="{ width: `${raceMetrics.tunedWidthPct}%` }"
                            />
                        </div>
                        <dl class="flex flex-wrap items-center gap-4 font-mono text-xs text-slate-700 tabular-nums">
                            <div>
                                <dt class="sr-only">Wall time</dt>
                                <dd>Wall: <strong class="text-slate-950">{{ formatDurationMs(liveRace.tuned.wall_ms) }}</strong></dd>
                            </div>
                            <div>
                                <dt class="sr-only">SQL time</dt>
                                <dd>SQL: <strong class="text-slate-950">{{ formatDurationMs(liveRace.tuned.sql_total_ms) }}</strong></dd>
                            </div>
                            <div>
                                <dt class="sr-only">Queries</dt>
                                <dd>{{ liveRace.tuned.query_count }} queries</dd>
                            </div>
                        </dl>
                    </article>
                </div>
            </div>
        </section>

        <!-- 2. Offset Drift vs. Cursor Stability Live Visualizer -->
        <section
            data-testid="stress-drift-lab"
            aria-label="Offset drift versus cursor stability visualizer"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Offset Drift vs. Cursor Stability Visualizer
                        </h2>
                        <span
                            data-testid="drift-active-count"
                            class="rounded-full bg-slate-100 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-slate-800 tabular-nums"
                        >
                            Active drift rows: {{ activeDriftCount }}
                        </span>
                    </div>
                    <p class="text-xs text-slate-600">
                        Inserts top <code class="font-mono text-slate-800">SHP-DRIFT-*</code> rows between Page 1 and Page 2 to demonstrate why Offset repeats rows while Cursor keysets stay duplicate-free.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-testid="drift-insert-btn"
                        :disabled="!props.seeded || isMutatingDrift || isCheckingDrift"
                        class="inline-flex min-h-9 items-center justify-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60"
                        @click="runStreamMutation('insert')"
                    >
                        Insert 3 Top Rows
                    </button>

                    <button
                        type="button"
                        data-testid="drift-cleanup-btn"
                        :disabled="!props.seeded || isMutatingDrift || isCheckingDrift"
                        class="inline-flex min-h-9 items-center justify-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60"
                        @click="runStreamMutation('cleanup')"
                    >
                        Cleanup Drift Rows
                    </button>

                    <button
                        type="button"
                        data-testid="drift-check-btn"
                        :disabled="!props.seeded || isMutatingDrift || isCheckingDrift"
                        class="inline-flex min-h-9 items-center justify-center rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                        @click="runDriftCheck"
                    >
                        {{ isCheckingDrift ? 'Checking Drift…' : 'Step Page 1 → Page 2 Drift Check' }}
                    </button>
                </div>
            </div>

            <div
                v-if="lastInsertedRefs.length > 0"
                class="flex flex-wrap items-center gap-1.5 rounded-lg border border-slate-200/80 bg-slate-50 px-3 py-2 text-xs"
            >
                <span class="font-medium text-slate-700">Latest inserted references:</span>
                <code
                    v-for="refCode in lastInsertedRefs"
                    :key="refCode"
                    class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-slate-900 ring-1 ring-inset ring-slate-200"
                >
                    {{ refCode }}
                </code>
            </div>

            <div
                v-if="driftError !== null"
                data-testid="stress-drift-error"
                role="alert"
                class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-900"
            >
                {{ driftError }}
            </div>

            <div v-if="driftResult !== null" data-testid="stress-drift-results" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <article
                    data-testid="drift-offset-summary"
                    class="space-y-2.5 rounded-lg border p-3.5"
                    :class="
                        driftResult.offset_duplicate_ids.length > 0
                            ? 'border-rose-200 bg-rose-50/50'
                            : 'border-slate-200 bg-slate-50/60'
                    "
                >
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold text-slate-900">
                            Offset Mode (page=1 → page=2)
                        </h3>
                        <span
                            class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold tabular-nums"
                            :class="
                                driftResult.offset_duplicate_ids.length > 0
                                    ? 'bg-rose-100 text-rose-900'
                                    : 'bg-slate-200 text-slate-800'
                            "
                        >
                            Offset: {{ driftResult.offset_duplicate_ids.length }}
                            {{ driftResult.offset_duplicate_ids.length === 1 ? 'duplicate' : 'duplicates' }}
                        </span>
                    </div>
                    <p class="text-[11px] text-slate-600">
                        Page 1 captured {{ driftResult.offset_page1.length }} rows; after inserting 3 top rows, Page 2 shifted downward and repeated {{ driftResult.offset_duplicate_ids.length }} row(s).
                    </p>
                    <div class="flex flex-wrap gap-1">
                        <span
                            v-for="row in driftResult.offset_page2.slice(0, 6)"
                            :key="`offset-${row.id}`"
                            class="rounded px-1.5 py-0.5 font-mono text-[11px]"
                            :class="
                                driftResult.offset_duplicate_ids.includes(row.id)
                                    ? 'bg-rose-100 font-semibold text-rose-900 ring-1 ring-inset ring-rose-300'
                                    : 'bg-white text-slate-700 ring-1 ring-inset ring-slate-200'
                            "
                        >
                            {{ row.reference_code }}
                        </span>
                    </div>
                </article>

                <article
                    data-testid="drift-cursor-summary"
                    class="space-y-2.5 rounded-lg border p-3.5"
                    :class="
                        driftResult.cursor_duplicate_ids.length === 0
                            ? 'border-emerald-200 bg-emerald-50/50'
                            : 'border-rose-200 bg-rose-50/50'
                    "
                >
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold text-slate-900">
                            Cursor Mode (keyset next_cursor)
                        </h3>
                        <span
                            class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold tabular-nums"
                            :class="
                                driftResult.cursor_duplicate_ids.length === 0
                                    ? 'bg-emerald-100 text-emerald-900'
                                    : 'bg-rose-100 text-rose-900'
                            "
                        >
                            Cursor: {{ driftResult.cursor_duplicate_ids.length }}
                            {{ driftResult.cursor_duplicate_ids.length === 1 ? 'duplicate' : 'duplicates' }}
                        </span>
                    </div>
                    <p class="text-[11px] text-slate-600">
                        Page 2 seeks strictly past Page 1's keyset boundary (<code class="font-mono">id &lt; last_id</code>), guaranteeing zero duplicate rows regardless of top inserts.
                    </p>
                    <div class="flex flex-wrap gap-1">
                        <span
                            v-for="row in driftResult.cursor_page2.slice(0, 6)"
                            :key="`cursor-${row.id}`"
                            class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-slate-700 ring-1 ring-inset ring-slate-200"
                        >
                            {{ row.reference_code }}
                        </span>
                    </div>
                </article>
            </div>
        </section>

        <!-- 3. Concurrent Burst & Percentile Histogram -->
        <section
            data-testid="stress-burst-lab"
            aria-label="Concurrent burst and percentile histogram"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                <div class="space-y-0.5">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Concurrent Burst &amp; Percentile Histogram
                    </h2>
                    <p class="text-xs text-slate-600">
                        Runs repeated server bursts via <code class="font-mono text-slate-800">POST /demo/stress-test/chaos/burst</code> and computes <code class="font-mono text-slate-800">p50 / p90 / p95 / p99</code> against the preset SLA budget.
                    </p>
                </div>

                <div class="flex flex-wrap items-end gap-3">
                    <div class="space-y-1">
                        <label
                            for="burst-preset-select"
                            class="block text-xs font-medium text-slate-700"
                        >
                            Workload Preset
                        </label>
                        <select
                            id="burst-preset-select"
                            data-testid="burst-preset-select"
                            :value="burstPreset"
                            class="min-h-9 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-900"
                            @change="onBurstPresetChange"
                        >
                            <option
                                v-for="option in BURST_PRESET_OPTIONS"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>

                    <div class="space-y-1">
                        <label
                            for="burst-iterations-slider"
                            class="block text-xs font-medium text-slate-700 tabular-nums"
                        >
                            Iterations: <strong class="font-mono">{{ burstIterations }}</strong>
                        </label>
                        <input
                            id="burst-iterations-slider"
                            data-testid="burst-iterations-slider"
                            type="range"
                            min="3"
                            max="12"
                            step="1"
                            :value="burstIterations"
                            class="h-9 w-32 accent-indigo-600"
                            @input="onBurstIterationsInput"
                        />
                    </div>

                    <button
                        type="button"
                        data-testid="run-chaos-burst"
                        :disabled="!props.seeded || isRunningBurst"
                        class="inline-flex min-h-9 items-center justify-center rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                        @click="runChaosBurst"
                    >
                        {{ isRunningBurst ? 'Running Burst…' : 'Run Chaos Burst' }}
                    </button>
                </div>
            </div>

            <div
                v-if="burstError !== null"
                data-testid="stress-burst-error"
                role="alert"
                class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-900"
            >
                {{ burstError }}
            </div>

            <div v-if="burstResult !== null" data-testid="stress-burst-results" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2 text-xs">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span
                            data-testid="burst-sla-status"
                            class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold"
                            :class="
                                burstResult.sla_passed
                                    ? 'bg-emerald-100 text-emerald-900'
                                    : 'bg-rose-100 text-rose-900'
                            "
                        >
                            {{
                                burstResult.sla_passed
                                    ? `SLA Passed (<= ${formatDurationMs(burstResult.sla_budget_ms)})`
                                    : `SLA Exceeded (> ${formatDurationMs(burstResult.sla_budget_ms)})`
                            }}
                        </span>

                        <span
                            data-testid="burst-plan-badge"
                            class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                            :class="PLAN_BADGE_META[burstResult.worst_plan].badgeClass"
                        >
                            {{ burstResult.worst_plan }}
                        </span>

                        <span
                            v-if="burstResult.memory_peak_mb !== undefined"
                            data-testid="burst-memory-peak"
                            class="font-mono text-slate-700 tabular-nums"
                        >
                            Peak RAM: <strong class="text-slate-950">{{ burstResult.memory_peak_mb.toFixed(2) }} MB</strong>
                        </span>
                    </div>

                    <span class="font-mono text-[11px] text-slate-600 tabular-nums">
                        min {{ formatDurationMs(burstResult.percentiles.min) }} · max {{ formatDurationMs(burstResult.percentiles.max) }} · {{ burstResult.iterations }} runs
                    </span>
                </div>

                <div data-testid="burst-percentile-chart" class="space-y-2">
                    <div
                        v-for="bar in percentileBars"
                        :key="bar.key"
                        :data-percentile-bar="bar.key"
                        class="grid grid-cols-[44px_1fr_84px] items-center gap-3"
                    >
                        <span class="font-mono text-xs font-semibold text-slate-700">
                            {{ bar.label }}
                        </span>
                        <div class="h-3.5 overflow-hidden rounded-full bg-slate-100 ring-1 ring-inset ring-slate-200/80">
                            <div
                                class="h-full rounded-full transition-all duration-300"
                                :class="bar.exceedsBudget ? 'bg-rose-500' : 'bg-indigo-600'"
                                :style="{ width: `${bar.widthPct}%` }"
                            />
                        </div>
                        <span class="text-right font-mono text-xs font-semibold text-slate-900 tabular-nums">
                            {{ formatDurationMs(bar.ms) }}
                        </span>
                    </div>
                </div>
            </div>
        </section>

        <!-- 4. Break the Table Client Chaos & Exportable SLA Scorecard -->
        <div data-testid="stress-client-chaos" class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <!-- Stale-Request Race Test -->
            <section
                data-testid="stress-race-test-card"
                aria-label="Stale-request AbortController race test"
                class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-0.5">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Stale-Request Race Test
                        </h2>
                        <p class="text-xs text-slate-600">
                            Fires 5 rapid search requests via <code class="font-mono text-slate-800">AbortController</code> + sequence guard so stale responses #1–#4 abort cleanly and only #5 applies.
                        </p>
                    </div>

                    <button
                        type="button"
                        data-testid="run-stale-race-test"
                        :disabled="!props.seeded || isRunningStaleRace"
                        class="inline-flex min-h-9 shrink-0 items-center justify-center rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-slate-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                        @click="runStaleRequestRaceTest"
                    >
                        {{ isRunningStaleRace ? 'Running Race…' : 'Run Stale-Request Race Test' }}
                    </button>
                </div>

                <div
                    v-if="staleRaceError !== null"
                    role="alert"
                    class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-900"
                >
                    {{ staleRaceError }}
                </div>

                <div v-if="staleRaceResult !== null" data-testid="stress-stale-race-results" class="space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2 text-xs">
                        <span class="font-semibold text-emerald-950">
                            {{ staleRaceResult.aborted_count }} aborted / {{ staleRaceResult.applied_count }} applied in order
                        </span>
                        <span class="font-mono text-[11px] text-emerald-800">
                            Winner: #{{ staleRaceResult.applied_sequence ?? 'none' }}
                        </span>
                    </div>

                    <ul class="space-y-1.5">
                        <li
                            v-for="entry in staleRaceResult.entries"
                            :key="entry.sequence"
                            :data-race-entry="entry.sequence"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-1.5 font-mono text-[11px]"
                        >
                            <div class="flex items-center gap-2">
                                <span class="font-semibold text-slate-900">#{{ entry.sequence }}</span>
                                <span class="text-slate-700">{{ entry.search_term }}</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase"
                                    :class="
                                        entry.status === 'applied'
                                            ? 'bg-emerald-100 text-emerald-900'
                                            : entry.status === 'aborted'
                                              ? 'bg-amber-100 text-amber-900'
                                              : 'bg-slate-200 text-slate-800'
                                    "
                                >
                                    {{ entry.status }}
                                </span>
                                <span class="text-slate-600">{{ entry.message }}</span>
                            </div>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- Exportable SLA Scorecard -->
            <section
                data-testid="stress-sla-scorecard"
                aria-label="Exportable stress SLA scorecard"
                class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-0.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-sm font-semibold text-slate-900">
                                Exportable SLA Scorecard
                            </h2>
                            <span
                                data-testid="scorecard-overall-badge"
                                class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold uppercase"
                                :class="
                                    scorecard.overall_status === 'pass'
                                        ? 'bg-emerald-100 text-emerald-900'
                                        : scorecard.overall_status === 'fail'
                                          ? 'bg-rose-100 text-rose-900'
                                          : 'bg-indigo-100 text-indigo-900'
                                "
                            >
                                {{ scorecard.passed_count }} pass · {{ scorecard.failed_count }} fail · {{ scorecard.pending_count }} pending
                            </span>
                        </div>
                        <p class="text-xs text-slate-600">
                            Aggregates server benchmark, burst percentiles, EXPLAIN plans, drift stability, and live browser CLS/DOM/FPS metrics.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-testid="copy-scorecard-markdown"
                            class="inline-flex min-h-9 items-center justify-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 shadow-2xs transition-colors hover:bg-slate-50"
                            @click="copyScorecardMarkdown"
                        >
                            {{ copiedScorecard ? 'Copied Markdown' : 'Copy Markdown' }}
                        </button>
                        <button
                            type="button"
                            data-testid="download-scorecard-json"
                            class="inline-flex min-h-9 items-center justify-center rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700"
                            @click="downloadScorecardJson"
                        >
                            Download JSON
                        </button>
                    </div>
                </div>

                <p
                    v-if="scorecardNotice !== null"
                    role="status"
                    class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
                >
                    {{ scorecardNotice }}
                </p>

                <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    <li
                        v-for="check in scorecard.checks"
                        :key="check.key"
                        :data-scorecard-check="check.key"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                    >
                        <div class="space-y-0.5">
                            <p class="font-medium text-slate-900">{{ check.label }}</p>
                            <p class="font-mono text-[11px] text-slate-600">
                                Target: {{ check.target }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2.5">
                            <span class="font-mono text-[11px] text-slate-800 tabular-nums">
                                {{ check.measured }}
                            </span>
                            <span
                                class="rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold uppercase"
                                :class="
                                    check.status === 'pass'
                                        ? 'bg-emerald-100 text-emerald-900'
                                        : check.status === 'fail'
                                          ? 'bg-rose-100 text-rose-900'
                                          : 'bg-slate-100 text-slate-700'
                                "
                            >
                                {{ check.status }}
                            </span>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
